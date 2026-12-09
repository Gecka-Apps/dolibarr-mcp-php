<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Providers;

use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * Application-wide authorisation, rate limiting and OAuth settings.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // routes/ai.php declares the OAuth endpoints MCP clients use, with
        // the consent checks of this server.
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The flag mirrors Dolibarr: it is copied at each login and checked
        // again during the session by RefreshDolibarrIdentity.
        Gate::define('administer', fn(User $user): bool => $user->is_admin);

        // Every attempt costs a round trip to Dolibarr, and a key is the
        // only credential: keep guessing slow.
        RateLimiter::for('auth', fn(Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));

        // Runs after AuthenticateMcp, which throttles failed attempts itself.
        RateLimiter::for('mcp', fn(Request $request): Limit => Limit::perMinute((int) config('mcp.rate_limits.requests'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn(Request $request, array $headers): JsonResponse => response()->json(
                ['message' => 'Too many requests.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                $headers,
            )));

        RateLimiter::for('oauth-register', fn(Request $request): Limit => Limit::perHour((int) config('mcp.rate_limits.registrations'))
            ->by((string) $request->ip())
            ->response(fn(Request $request, array $headers): JsonResponse => response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'Too many client registrations.',
            ], Response::HTTP_TOO_MANY_REQUESTS, $headers)));

        $this->configurePassport();
    }

    /**
     * Consent screen, scope and token lifetimes of the OAuth server.
     */
    protected function configurePassport(): void
    {
        // A client registers under any name it likes, so the consent screen
        // also names the host the browser is sent back to. The redirect URI
        // is one the client registered: Passport has checked it by now.
        Passport::authorizationView(function (array $parameters): Response {
            /** @var Request $request */
            $request = $parameters['request'];
            /** @var Client $client */
            $client = $parameters['client'];

            $uri = $request->string('redirect_uri')->toString() ?: ($client->redirect_uris[0] ?? '');
            $host = (string) parse_url($uri, PHP_URL_HOST);
            $port = parse_url($uri, PHP_URL_PORT);

            return response()->view('mcp.authorize', [
                ...$parameters,
                'redirectUri' => $uri,
                'redirectHost' => is_int($port) ? "{$host}:{$port}" : $host,
                'redirectsLocally' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true),
                'authorizationRequest' => $request->getRequestUri(),
            ]);
        });

        // A client that asks for no scope still gets the one /mcp requires.
        Passport::defaultScopes([Registrar::OAUTH_SCOPE]);

        // Each MCP request checks the user's permission and Dolibarr key
        // again, so the access token lifetime only bounds how long a leaked
        // token stays usable. Refresh tokens are replaced on every use: a
        // client left unused for 30 days has to be authorised again.
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
    }
}
