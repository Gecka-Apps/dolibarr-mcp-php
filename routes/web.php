<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Support\Facades\Route;

// Every page of the administration interface is rendered client side.
Route::view('/{any?}', 'app')
    ->where('any', '^(?!api/|mcp|oauth/|up$|\.well-known/).*$')
    ->name('spa');
