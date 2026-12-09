<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses the OAuth consent to a signed-in user without the use permission,
 * who would otherwise get a token that /mcp rejects.
 *
 * Guests go through: the authorization controller sends them to the sign-in
 * page.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class EnsureCanUseMcp
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ! $user->can_use) {
            return response()->view('mcp.denied', ['user' => $user], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
