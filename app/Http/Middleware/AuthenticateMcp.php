<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Mcp\McpContext;
use App\Models\User;
use App\Rules\NotEncryptedApiKey;
use App\Support\Settings;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Guards\TokenGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates MCP requests with either an OAuth access token issued by
 * this server or the caller's Dolibarr API key, sent as a bearer token or in
 * a DOLAPIKEY header.
 *
 * Both paths end the same way: the user must be registered locally and
 * hold the use permission, and their Dolibarr identity is resolved from a
 * key Dolibarr still accepts, along with the version of the instance,
 * which does not fail the request when it cannot be read. With an API key, the key presented is stored
 * on first use so later requests match it by hash; with an access token,
 * the key stored at the last sign-in is used.
 *
 * Failed attempts with a key unknown here are limited per IP address.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class AuthenticateMcp
{
    /**
     * Create the middleware.
     */
    public function __construct(
        protected Settings $settings,
        protected IdentityResolver $identities,
        protected DolibarrClientFactory $clients,
        protected VersionResolver $versions,
        protected AuthFactory $auth,
        protected RateLimiter $limiter,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        app()->forgetInstance(McpContext::class);

        if (! $this->settings->installed()) {
            return $this->deny(Response::HTTP_SERVICE_UNAVAILABLE, 'The MCP server is not installed yet.');
        }

        $token = $request->bearerToken();

        $context = is_string($token) && $this->isAccessToken($token)
            ? $this->authenticateWithAccessToken()
            : $this->authenticateWithApiKey($request);

        if ($context instanceof Response) {
            return $context;
        }

        $this->auth->guard()->setUser($context->user);

        app()->instance(McpContext::class, $context);

        return $next($request);
    }

    /**
     * Drop the request context once the response is sent, streamed bodies
     * included.
     */
    public function terminate(Request $request, Response $response): void
    {
        app()->forgetInstance(McpContext::class);
    }

    /**
     * Authenticate the owner of a Passport access token.
     *
     * Passport has already checked the signature, expiry and revocation of
     * the token, and that its user and client still exist. A stored key
     * that is missing or that Dolibarr rejects answers 401, so the client
     * starts a new authorization and the user signs in again.
     */
    protected function authenticateWithAccessToken(): McpContext|JsonResponse
    {
        $guard = $this->auth->guard('api');

        // The guard keeps the user it resolved, which would outlive the
        // request in a long-running worker or a test.
        if ($guard instanceof TokenGuard) {
            $guard->forgetUser();
        }

        $user = $guard->user();

        if (! $user instanceof User || ! $user->tokenCan(Registrar::OAUTH_SCOPE)) {
            return $this->unauthenticated('The access token is invalid, expired or revoked.');
        }

        if (! $user->can_use) {
            return $this->deny(Response::HTTP_FORBIDDEN, 'This Dolibarr user has no access to the MCP server.');
        }

        if ($user->api_key === null) {
            return $this->unauthenticated('No Dolibarr API key is stored for this user. Sign in to the server again.');
        }

        try {
            $identity = $this->identities->resolve($user->api_key);
        } catch (InvalidApiKeyException) {
            return $this->unauthenticated('Dolibarr rejected the stored API key. Sign in to the server again.');
        } catch (IdentityForbiddenException) {
            return $this->deny(Response::HTTP_FORBIDDEN, 'Dolibarr accepts this API key, but its user may not read their own user record.');
        } catch (DolibarrApiException) {
            return $this->deny(Response::HTTP_BAD_GATEWAY, 'Dolibarr cannot be reached.');
        }

        if ($identity->id !== $user->dolibarr_id) {
            return $this->unauthenticated('The stored API key belongs to another Dolibarr user. Sign in to the server again.');
        }

        return $this->context($user, $identity);
    }

    /**
     * Authenticate the owner of a Dolibarr API key.
     *
     * Only users an administrator registered locally get through.
     */
    protected function authenticateWithApiKey(Request $request): McpContext|JsonResponse
    {
        $key = $this->apiKey($request);

        if ($key === null) {
            return $this->unauthenticated('An OAuth access token or a Dolibarr API key is required.');
        }

        if (NotEncryptedApiKey::encrypted($key)) {
            return $this->unauthenticated('This is the encrypted form in which Dolibarr stores the key, and Dolibarr could not decrypt it. On the Dolibarr user card, generate a new key and copy it before saving the card.');
        }

        $user = User::query()->where('api_key_hash', User::hashApiKey($key))->first();
        $unknown = $user === null;

        // An unknown key is checked with Dolibarr, which makes this path an
        // oracle for guessing keys. Known keys are not counted, so users who
        // share an address with a misconfigured client keep working.
        $throttleKey = 'mcp-failed-key:' . $request->ip();

        if ($unknown && $this->limiter->tooManyAttempts($throttleKey, (int) config('mcp.rate_limits.failed_keys'))) {
            return $this->deny(Response::HTTP_TOO_MANY_REQUESTS, 'Too many failed attempts.')
                ->header('Retry-After', (string) $this->limiter->availableIn($throttleKey));
        }

        try {
            $identity = $this->identities->resolve($key, fresh: $unknown);
        } catch (InvalidApiKeyException) {
            if ($unknown) {
                $this->limiter->hit($throttleKey);
            }

            return $this->unauthenticated('Dolibarr rejected the API key.');
        } catch (IdentityForbiddenException) {
            return $this->deny(Response::HTTP_FORBIDDEN, 'Dolibarr accepts this API key, but its user may not read their own user record.');
        } catch (DolibarrApiException) {
            return $this->deny(Response::HTTP_BAD_GATEWAY, 'Dolibarr cannot be reached.');
        }

        $user ??= User::query()->where('dolibarr_id', $identity->id)->first();

        if ($user === null || $user->dolibarr_id !== $identity->id) {
            if ($unknown) {
                $this->limiter->hit($throttleKey);
            }

            return $this->deny(Response::HTTP_FORBIDDEN, 'This Dolibarr user is not registered on the MCP server.');
        }

        if (! $user->can_use) {
            return $this->deny(Response::HTTP_FORBIDDEN, 'This Dolibarr user has no access to the MCP server.');
        }

        return $this->context($user, $identity, $key);
    }

    /**
     * Whether a bearer token is a JWT, the format of Passport access tokens.
     * A Dolibarr API key is an opaque string that never decodes to a JWT
     * header.
     */
    protected function isAccessToken(string $token): bool
    {
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return false;
        }

        $header = json_decode((string) base64_decode(strtr($segments[0], '-_', '+/'), true), true);

        return is_array($header) && is_string($header['alg'] ?? null);
    }

    /**
     * API key presented by the client, if any.
     */
    protected function apiKey(Request $request): ?string
    {
        $key = $request->bearerToken() ?: $request->header('DOLAPIKEY');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Synchronise the user and build the context of the request, with the
     * version of the instance.
     */
    protected function context(User $user, DolibarrIdentity $identity, ?string $key = null): McpContext
    {
        $this->synchronize($user, $identity, $key);

        $client = $this->clients->forUser($user);

        return new McpContext($user, $identity, $client, $this->versions->resolve($client));
    }

    /**
     * Keep the local record in step with Dolibarr, store a key the user
     * presents for the first time and record the visit at most once a
     * minute.
     */
    protected function synchronize(User $user, DolibarrIdentity $identity, ?string $key): void
    {
        $user->fill([
            'is_admin' => $identity->admin,
            'login' => $identity->login,
            'name' => $identity->name,
            'email' => $identity->email,
        ]);

        if ($key !== null && $user->api_key_hash !== User::hashApiKey($key)) {
            $user->api_key = $key;
        }

        if ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subMinute())) {
            $user->last_seen_at = now();
        }

        if ($user->isDirty()) {
            $user->save();
        }
    }

    /**
     * Refusal asking the client to authenticate. On the MCP route, the
     * header gains the protected resource metadata URL on the way out.
     */
    protected function unauthenticated(string $message): JsonResponse
    {
        return $this->deny(Response::HTTP_UNAUTHORIZED, $message)
            ->header('WWW-Authenticate', 'Bearer realm="mcp"');
    }

    /**
     * JSON refusal with the given status.
     */
    protected function deny(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
