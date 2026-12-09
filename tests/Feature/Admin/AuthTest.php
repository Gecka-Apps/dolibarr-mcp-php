<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Models\User;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installServer();
});

it('creates a Dolibarr administrator on first sign-in', function () {
    $this->expectResolve('admin-key', null, $this->identity(4, 'boss'));

    $response = $this->postJson('/api/auth/login', ['api_key' => 'admin-key'])
        ->assertOk()
        ->assertJsonPath('data.dolibarr_id', 4)
        ->assertJsonPath('data.login', 'boss')
        ->assertJsonPath('data.is_admin', true)
        ->assertJsonPath('data.can_use', true)
        ->assertJsonPath('data.can_write', false)
        ->assertJsonPath('data.can_delete', false)
        ->assertJsonPath('data.has_api_key', true);

    $this->assertNoSecrets($response, 'admin-key');

    $user = User::query()->sole();
    expect($user->api_key)->toBe('admin-key');
    $this->assertAuthenticatedAs($user);
});

it('signs in a registered user and refreshes their record from Dolibarr', function () {
    $user = User::factory()->create([
        'dolibarr_id' => 12,
        'login' => 'old-login',
        'name' => 'Old Name',
        'email' => 'old@example.com',
        'api_key' => null,
        'is_admin' => true,
        'can_write' => true,
    ]);
    $this->expectResolve('fresh-key', null, $this->identity(12, 'jdoe', admin: false));

    $response = $this->postJson('/api/auth/login', ['api_key' => 'fresh-key'])
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.login', 'jdoe')
        ->assertJsonPath('data.name', 'Jdoe User')
        ->assertJsonPath('data.email', 'jdoe@example.com')
        ->assertJsonPath('data.is_admin', false)
        ->assertJsonPath('data.can_write', true)
        ->assertJsonPath('data.has_api_key', true);

    $this->assertNoSecrets($response, 'fresh-key');
    expect($user->fresh()->api_key)->toBe('fresh-key');
    $this->assertAuthenticatedAs($user);
});

it('refuses a Dolibarr user without a local record', function () {
    $this->expectResolve('user-key', null, $this->identity(30, 'stranger', admin: false));

    $this->postJson('/api/auth/login', ['api_key' => 'user-key'])
        ->assertForbidden()
        ->assertJsonStructure(['message']);

    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
});

it('rejects a key Dolibarr does not accept', function () {
    $this->expectResolve('bad-key', null, new InvalidApiKeyException('Unauthorized', 401));

    $this->postJson('/api/auth/login', ['api_key' => 'bad-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('api_key');

    $this->assertGuest();
});

it('rejects a key whose owner may not read their own record', function () {
    $this->expectResolve('limited-key', null, new IdentityForbiddenException('Forbidden', 403));

    $this->postJson('/api/auth/login', ['api_key' => 'limited-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('api_key');

    $this->assertGuest();
});

it('answers 503 when Dolibarr cannot be reached', function () {
    $this->expectResolve('admin-key', null, new DolibarrApiException('Connection refused', 0));

    $response = $this->postJson('/api/auth/login', ['api_key' => 'admin-key'])
        ->assertServiceUnavailable()
        ->assertJsonStructure(['message']);

    $this->assertNoSecrets($response, 'admin-key');
    $this->assertGuest();
});

it('gives the reason Dolibarr cannot check the key', function () {
    $this->expectResolve('admin-key', null, new DolibarrApiException('Maintenance', 503, 'Maintenance in progress'));

    $this->postJson('/api/auth/login', ['api_key' => 'admin-key'])
        ->assertServiceUnavailable()
        ->assertJsonPath('message', 'Dolibarr answers with HTTP 503: Maintenance in progress');
});

it('refuses the encrypted form of a key before contacting Dolibarr', function (string $key) {
    $this->forbidResolve();

    $this->postJson('/api/auth/login', ['api_key' => $key])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['api_key' => 'This is the encrypted form in which Dolibarr stores the key']);

    $this->assertGuest();
})->with('encrypted api keys');

it('requires a key', function () {
    $this->forbidResolve();

    $this->postJson('/api/auth/login', [])->assertUnprocessable()->assertJsonValidationErrors('api_key');
});

it('answers in JSON to a client that does not ask for it', function () {
    $this->forbidResolve();

    $this->post('/api/auth/login')->assertUnprocessable()->assertJsonValidationErrors('api_key');
    $this->get('/api/auth/me')->assertUnauthorized()->assertJsonStructure(['message']);
});

it('regenerates the session on sign-in', function () {
    $this->expectResolve('admin-key', null, $this->identity());
    $this->startSession();
    $before = session()->getId();

    $this->postJson('/api/auth/login', ['api_key' => 'admin-key'])->assertOk();

    expect(session()->getId())->not->toBe($before);
});

it('rate limits the sign-in attempts', function () {
    $this->forbidResolve();

    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/auth/login', [])->assertUnprocessable();
    }

    $this->postJson('/api/auth/login', [])->assertTooManyRequests();
});

it('returns the signed-in user', function () {
    $user = User::factory()->create(['api_key' => 'secret-key']);

    $response = $this->signIn($user)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.has_api_key', true);

    $this->assertNoSecrets($response, 'secret-key');
});

it('answers 401 to an anonymous visitor asking who they are', function () {
    $this->getJson('/api/auth/me')->assertUnauthorized();
});

it('signs out', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/api/auth/logout')->assertNoContent();

    $this->assertGuest();
});

it('answers 401 to an anonymous sign-out', function () {
    $this->postJson('/api/auth/logout')->assertUnauthorized();
});
