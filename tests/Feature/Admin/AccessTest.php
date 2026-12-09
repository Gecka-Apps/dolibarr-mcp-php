<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Models\User;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

dataset('installed routes', [
    'login' => ['POST', '/api/auth/login'],
    'logout' => ['POST', '/api/auth/logout'],
    'me' => ['GET', '/api/auth/me'],
    'tools' => ['GET', '/api/tools'],
    'list users' => ['GET', '/api/users'],
    'register user' => ['POST', '/api/users'],
    'update user' => ['PATCH', '/api/users/1'],
    'delete user' => ['DELETE', '/api/users/1'],
    'Dolibarr users' => ['GET', '/api/dolibarr-users'],
    'show settings' => ['GET', '/api/settings'],
    'update settings' => ['PUT', '/api/settings'],
    'test database' => ['POST', '/api/settings/test-db'],
    'show update' => ['GET', '/api/update'],
    'start update' => ['POST', '/api/update'],
    'check for update' => ['POST', '/api/update/check'],
    'update step' => ['POST', '/api/update/step'],
]);

dataset('admin routes', [
    'list users' => ['GET', '/api/users'],
    'register user' => ['POST', '/api/users'],
    'update user' => ['PATCH', '/api/users/1'],
    'delete user' => ['DELETE', '/api/users/1'],
    'Dolibarr users' => ['GET', '/api/dolibarr-users'],
    'show settings' => ['GET', '/api/settings'],
    'update settings' => ['PUT', '/api/settings'],
    'test database' => ['POST', '/api/settings/test-db'],
    'show update' => ['GET', '/api/update'],
    'start update' => ['POST', '/api/update'],
    'check for update' => ['POST', '/api/update/check'],
    'update step' => ['POST', '/api/update/step'],
]);

it('answers 409 to an anonymous visitor while not installed', function (string $method, string $uri) {
    $this->forbidResolve();

    $this->json($method, $uri)->assertStatus(409)->assertJsonStructure(['message']);
})->with('installed routes');

it('answers 409 to a signed-in user while not installed', function (string $method, string $uri) {
    $this->forbidResolve();

    $this->actingAs(User::factory()->admin()->create())
        ->json($method, $uri)
        ->assertStatus(409)
        ->assertJsonStructure(['message']);
})->with('installed routes');

it('answers 401 to an anonymous visitor once installed', function (string $method, string $uri) {
    $this->installServer();

    $this->json($method, $uri)->assertUnauthorized()->assertJsonStructure(['message']);
})->with('admin routes');

it('answers 403 to a user who is not an administrator', function (string $method, string $uri) {
    $this->installServer();
    $user = User::factory()->create(['id' => 1, 'can_write' => true, 'can_delete' => true, 'can_sql' => true, 'can_accounting' => true]);

    $this->signIn($user)->json($method, $uri)->assertForbidden()->assertJsonStructure(['message']);

    expect($user->fresh())->not->toBeNull();
})->with('admin routes');

it('lets a user who is not an administrator see their own record', function () {
    $this->installServer();

    $this->signIn(User::factory()->create())->getJson('/api/auth/me')->assertOk();
});
