<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale from the language chosen in the interface,
 * which keeps it in the "locale" cookie, else from the Accept-Language
 * header. English unless French is asked for.
 *
 * The cookie is left unencrypted, so it can be read here ahead of the web
 * middleware group, for the pages that run outside of it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SetLocale
{
    /**
     * Name of the cookie holding the interface language.
     */
    public const COOKIE = 'locale';

    /**
     * Supported locales, the default first.
     */
    public const LOCALES = ['en', 'fr'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $chosen = $request->cookies->get(self::COOKIE);

        app()->setLocale(in_array($chosen, self::LOCALES, true)
            ? $chosen
            : (string) $request->getPreferredLanguage(self::LOCALES));

        return $next($request);
    }
}
