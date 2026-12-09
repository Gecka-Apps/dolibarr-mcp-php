<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks the stored Dolibarr key of the signed-in user before an OAuth
 * authorization, since every token issued now will run on that key.
 *
 * A key Dolibarr rejects ends the session, and the user signs in again
 * with a working key before the authorization resumes. Passport would
 * otherwise approve the request on the strength of the session alone, and
 * even skip the consent screen when an earlier token of the same client is
 * still valid. When Dolibarr cannot be reached, the session is kept and the
 * request fails.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class VerifyStoredApiKey
{
    /**
     * Create the middleware.
     */
    public function __construct(protected IdentityResolver $identities) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException when the stored key no longer works
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        try {
            $works = $user->api_key !== null
                && $this->identities->resolve($user->api_key, fresh: true)->id === $user->dolibarr_id;
        } catch (InvalidApiKeyException|IdentityForbiddenException) {
            $works = false;
        } catch (DolibarrApiException) {
            return response()->view('mcp.unavailable', [
                'message' => __('Dolibarr cannot be reached.'),
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if ($works) {
            return $next($request);
        }

        auth()->guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        throw new AuthenticationException(guards: ['web']);
    }
}
