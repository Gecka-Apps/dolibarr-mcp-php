<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Http\Controllers\AuthController;
use App\Http\Middleware\AuthenticateMcp;
use App\Http\Middleware\EnsureCanUseMcp;
use App\Http\Middleware\EnsureOAuthAvailable;
use App\Http\Middleware\PruneOAuthRecords;
use App\Http\Middleware\VerifyStoredApiKey;
use App\Mcp\Servers\DolibarrServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Route::middleware(EnsureOAuthAvailable::class)->group(function (): void {
    // Discovery documents, open to any client.
    Route::middleware('throttle')->group(fn() => Mcp::oauthRoutes(registration: false));

    // Dynamic client registration, under the name the discovery document
    // looks up. config/mcp.php restricts the redirect URIs.
    Route::post('oauth/register', OAuthRegisterController::class)
        ->middleware(['throttle:oauth-register', PruneOAuthRecords::class])
        ->name('mcp.oauth.register');

    // The subset of Passport's routes the authorization code flow needs,
    // under Passport's route names, which the discovery documents point to.
    // Consent is refused to users without the use permission, and requires
    // a stored Dolibarr key that still works.
    Route::prefix('oauth')->name('passport.')->group(function (): void {
        Route::post('token', [AccessTokenController::class, 'issueToken'])
            ->middleware(['throttle', PruneOAuthRecords::class])
            ->name('token');

        Route::middleware('web')->group(function (): void {
            Route::get('authorize', [AuthorizationController::class, 'authorize'])
                ->middleware([EnsureCanUseMcp::class, VerifyStoredApiKey::class])
                ->name('authorizations.authorize');

            // "Not you?" on the consent screen.
            Route::post('authorize/switch', [AuthController::class, 'switchAccount'])
                ->name('authorizations.switch');

            Route::middleware('auth')->group(function (): void {
                Route::post('authorize', [ApproveAuthorizationController::class, 'approve'])
                    ->middleware(EnsureCanUseMcp::class)
                    ->name('authorizations.approve');

                Route::delete('authorize', [DenyAuthorizationController::class, 'deny'])
                    ->name('authorizations.deny');
            });
        });
    });
});

Mcp::web('/mcp', DolibarrServer::class)->middleware([AuthenticateMcp::class, 'throttle:mcp']);
