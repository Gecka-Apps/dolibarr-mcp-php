<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 409 once the installation step has been completed, so the
 * installation route cannot replace the configured instance.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class EnsureNotInstalled
{
    /**
     * Create the middleware.
     */
    public function __construct(protected Settings $settings) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($this->settings->installed(), Response::HTTP_CONFLICT, __('The server is already installed.'));

        return $next($request);
    }
}
