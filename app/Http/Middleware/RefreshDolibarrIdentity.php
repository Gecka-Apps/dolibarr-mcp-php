<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the identity and admin flag of a session user in step with
 * Dolibarr, by resolving the stored key again at most once per interval.
 *
 * A key that Dolibarr rejects, that belongs to another Dolibarr user, or
 * that is no longer stored ends the session. When Dolibarr cannot be
 * reached, the flag of the last successful check is kept and the check is
 * retried after a shorter delay: an outage neither locks administrators out
 * nor changes what anyone may do, and Dolibarr answers a revoked key or a
 * disabled user with a rejection, not with an outage.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class RefreshDolibarrIdentity
{
    /**
     * Seconds a successful check is trusted.
     */
    public const INTERVAL = 300;

    /**
     * Seconds before a check that met an outage is tried again.
     */
    public const RETRY_INTERVAL = 60;

    /**
     * Create the middleware.
     */
    public function __construct(
        protected IdentityResolver $identities,
        protected Cache $cache,
    ) {}

    /**
     * Cache entry marking a recent check of a user's current key.
     */
    public static function cacheKey(User $user): string
    {
        return 'dolibarr.identity-check.' . $user->id . '.' . $user->api_key_hash;
    }

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        // The hash tells the same without decrypting the key.
        if ($user->api_key_hash === null) {
            $this->endSession($request, __('No Dolibarr API key is stored for you anymore. Sign in again.'));
        }

        $key = self::cacheKey($user);

        if ($this->cache->has($key)) {
            return $next($request);
        }

        try {
            $identity = $this->identities->resolve((string) $user->api_key, fresh: true);
        } catch (InvalidApiKeyException|IdentityForbiddenException) {
            $this->endSession($request, __('Dolibarr no longer accepts your API key. Sign in again.'));
        } catch (DolibarrApiException) {
            $this->cache->put($key, true, self::RETRY_INTERVAL);

            return $next($request);
        }

        if ($identity->id !== $user->dolibarr_id) {
            $this->endSession($request, __('Your API key belongs to another Dolibarr user. Sign in again.'));
        }

        $user->fill([
            'is_admin' => $identity->admin,
            'login' => $identity->login,
            'name' => $identity->name,
            'email' => $identity->email,
        ]);

        if ($user->isDirty()) {
            $user->save();
        }

        $this->cache->put($key, true, self::INTERVAL);

        return $next($request);
    }

    /**
     * Sign the user out and answer 401.
     */
    protected function endSession(Request $request, string $message): never
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        abort(Response::HTTP_UNAUTHORIZED, $message);
    }
}
