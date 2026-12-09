<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DolibarrUserController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\TimezoneController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\UpdateController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureNotInstalled;
use App\Http\Middleware\RefreshDolibarrIdentity;
use Illuminate\Support\Facades\Route;

// Loaded with the web middleware group: the SPA authenticates with the
// session cookie and sends the XSRF token.

Route::get('status', StatusController::class);
Route::get('timezones', TimezoneController::class);

Route::post('install', InstallController::class)
    ->middleware([EnsureNotInstalled::class, 'throttle:auth']);

Route::middleware(EnsureInstalled::class)->group(function (): void {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');

    Route::middleware('auth')->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware(RefreshDolibarrIdentity::class)->group(function (): void {
            Route::get('auth/me', [AuthController::class, 'me']);
            Route::get('tools', ToolController::class);

            Route::middleware('can:administer')->group(function (): void {
                Route::apiResource('users', UserController::class)->except('show');
                Route::get('dolibarr-users', DolibarrUserController::class);

                Route::get('settings', [SettingsController::class, 'show']);
                Route::put('settings', [SettingsController::class, 'update']);
                Route::post('settings/test-db', [SettingsController::class, 'testDatabase']);

                Route::get('update', [UpdateController::class, 'show']);
                Route::post('update', [UpdateController::class, 'start']);
                Route::post('update/check', [UpdateController::class, 'check']);
                Route::post('update/step', [UpdateController::class, 'step']);
            });
        });
    });
});
