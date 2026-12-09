<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\UpgradeSchema;
use App\Support\Release\Site;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use League\OAuth2\Server\Exception\OAuthServerException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function (): void {
            // The administration API is called by the same-origin SPA and
            // relies on the session cookie, hence the web middleware group.
            Route::middleware('web')
                ->prefix('api')
                ->group(base_path('routes/api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Route middleware is sorted by priority, which would otherwise run
        // the authentication check first and answer 401 instead of 409.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: EnsureInstalled::class,
        );

        // There is no "login" route: the interface signs users in itself. An
        // OAuth authorization request is resumed once the user has signed in.
        $middleware->redirectGuestsTo(fn(Request $request): string => $request->routeIs('passport.authorizations.authorize')
            ? route('spa', ['any' => 'login', 'redirect' => $request->getRequestUri()])
            : route('spa'));

        // Leading or trailing spaces can be part of a database password.
        $middleware->trimStrings(except: ['db.password']);

        if (Site::deployed()) {
            $middleware->prepend(UpgradeSchema::class);
        }

        // Ahead of everything else, so that every message of the request,
        // the update notice included, is in the visitor's language.
        $middleware->encryptCookies(except: [SetLocale::COOKIE]);
        $middleware->prepend(SetLocale::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Passport's token guard reports every bearer token it rejects. An
        // expired or revoked token is a client error, answered with 401.
        $exceptions->dontReport(OAuthServerException::class);

        $exceptions->shouldRenderJsonWhen(
            fn(Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// A deployed release lives in releases/<version>/ and shares the .env file,
// storage and public folders of the site root with the other releases.
if (($root = Site::root()) !== null) {
    $app->useEnvironmentPath($root);
    $app->useStoragePath($root . '/storage');
    $app->usePublicPath($root . '/public');

    // DB_DATABASE, when set, still wins over the database in storage.
    $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
        $config = $app['config'];

        if ($config->get('database.connections.sqlite.database') === $app->databasePath('database.sqlite')) {
            $config->set('database.connections.sqlite.database', $app->storagePath('database.sqlite'));
        }
    });
}

return $app;
