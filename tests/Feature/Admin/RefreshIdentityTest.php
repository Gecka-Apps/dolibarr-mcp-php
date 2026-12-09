<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Http\Middleware\RefreshDolibarrIdentity;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installServer();
    $this->admin = User::factory()->admin()->create(['dolibarr_id' => 5, 'login' => 'admin', 'api_key' => 'admin-key']);

    $this->resolves = function (DolibarrIdentity|Throwable $result, int $times = 1, string $key = 'admin-key'): void {
        $this->mock(IdentityResolver::class, function (MockInterface $mock) use ($result, $times, $key): void {
            $expectation = $mock->shouldReceive('resolve')->times($times)->with($key, null, true);

            $result instanceof Throwable ? $expectation->andThrow($result) : $expectation->andReturn($result);
        });
    };
});

it('withdraws the administration from a user demoted in Dolibarr', function () {
    ($this->resolves)($this->identity(5, 'admin', admin: false));

    $this->actingAs($this->admin)->getJson('/api/users')->assertForbidden();

    expect($this->admin->fresh()->is_admin)->toBeFalse();
    $this->assertAuthenticatedAs($this->admin);
});

it('grants the administration to a user promoted in Dolibarr', function () {
    $user = User::factory()->create(['dolibarr_id' => 9, 'api_key' => 'user-key']);
    ($this->resolves)($this->identity(9, 'jdoe'), key: 'user-key');

    $this->actingAs($user)->getJson('/api/users')->assertOk();

    expect($user->fresh()->is_admin)->toBeTrue();
});

it('refreshes the identity on the user record', function () {
    ($this->resolves)($this->identity(5, 'renamed'));

    $this->actingAs($this->admin)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('data.login', 'renamed')
        ->assertJsonPath('data.email', 'renamed@example.com');
});

it('ends the session when Dolibarr no longer accepts the key', function () {
    ($this->resolves)(new InvalidApiKeyException('Unauthorized', 401));

    $response = $this->actingAs($this->admin)->getJson('/api/settings')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);

    $this->assertNoSecrets($response, 'admin-key');
    $this->assertGuest();
    expect($this->admin->fresh()->is_admin)->toBeTrue();
});

it('ends the session when Dolibarr no longer lets the user read their own record', function () {
    ($this->resolves)(new IdentityForbiddenException('Forbidden', 403));

    $this->actingAs($this->admin)->getJson('/api/settings')->assertUnauthorized();

    $this->assertGuest();
});

it('ends the session when the key belongs to another Dolibarr user', function () {
    ($this->resolves)($this->identity(6, 'someone'));

    $this->actingAs($this->admin)->getJson('/api/users')->assertUnauthorized();

    $this->assertGuest();
    expect($this->admin->fresh()->login)->toBe('admin');
});

it('ends the session of a user whose key was erased, without asking Dolibarr', function () {
    $this->forbidResolve();
    Cache::put(RefreshDolibarrIdentity::cacheKey($this->admin), true, RefreshDolibarrIdentity::INTERVAL);
    $this->admin->update(['api_key' => null]);

    $this->actingAs($this->admin)->getJson('/api/auth/me')->assertUnauthorized();

    $this->assertGuest();
});

it('checks the identity at most once per interval', function () {
    ($this->resolves)($this->identity(5, 'admin'), times: 2);

    $this->actingAs($this->admin)->getJson('/api/users')->assertOk();
    $this->getJson('/api/settings')->assertOk();
    $this->getJson('/api/auth/me')->assertOk();

    $this->travel(RefreshDolibarrIdentity::INTERVAL + 1)->seconds();

    $this->getJson('/api/users')->assertOk();
});

it('keeps the last confirmed flag while Dolibarr is unreachable', function () {
    ($this->resolves)(new DolibarrApiException('Connection refused', 0), times: 2);

    $this->actingAs($this->admin)->getJson('/api/users')->assertOk();
    $this->getJson('/api/users')->assertOk();

    expect($this->admin->fresh()->is_admin)->toBeTrue();
    $this->assertAuthenticatedAs($this->admin);

    $this->travel(RefreshDolibarrIdentity::RETRY_INTERVAL + 1)->seconds();

    $this->getJson('/api/users')->assertOk();
});

it('grants nothing while Dolibarr is unreachable', function () {
    $user = User::factory()->create(['dolibarr_id' => 9, 'api_key' => 'user-key']);
    ($this->resolves)(new DolibarrApiException('Connection refused', 0), key: 'user-key');

    $this->actingAs($user)->getJson('/api/users')->assertForbidden();

    expect($user->fresh()->is_admin)->toBeFalse();
});

it('signs out without asking Dolibarr', function () {
    $this->forbidResolve();

    $this->actingAs($this->admin)->postJson('/api/auth/logout')->assertNoContent();
});
