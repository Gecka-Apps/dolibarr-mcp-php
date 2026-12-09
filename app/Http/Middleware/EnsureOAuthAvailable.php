<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Support\PassportKeys;
use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 503 on the OAuth endpoints unless the server is installed and the
 * signing keys exist, like /mcp does before installation.
 *
 * The consent page gets an HTML page; the other endpoints, called by OAuth
 * clients, get an OAuth error document.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class EnsureOAuthAvailable
{
    /**
     * Create the middleware.
     */
    public function __construct(
        protected Settings $settings,
        protected PassportKeys $keys,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->settings->installed() && $this->keys->exist()) {
            return $next($request);
        }

        $message = $this->settings->installed()
            ? __('The OAuth signing keys are missing.')
            : __('The server is not installed yet.');

        if ($request->routeIs('passport.authorizations.*')) {
            return response()->view('mcp.unavailable', ['message' => $message], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return response()->json([
            'error' => 'temporarily_unavailable',
            'error_description' => $message,
        ], Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
