<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Models\User;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installServer();
    $this->admin = User::factory()->admin()->create(['login' => 'admin', 'api_key' => 'admin-key']);
});

it('lists the users by login', function () {
    User::factory()->create(['login' => 'zoe', 'api_key' => 'zoe-key']);
    User::factory()->create(['login' => 'bob', 'api_key' => null]);

    $response = $this->signIn($this->admin)
        ->getJson('/api/users')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.login', 'admin')
        ->assertJsonPath('data.1.login', 'bob')
        ->assertJsonPath('data.1.has_api_key', false)
        ->assertJsonPath('data.2.login', 'zoe')
        ->assertJsonPath('data.2.has_api_key', true);

    $this->assertNoSecrets($response, 'admin-key', 'zoe-key');
});

it('registers a Dolibarr user from the Dolibarr record', function () {
    $this->clientFor($this->admin)
        ->shouldReceive('get')
        ->once()
        ->with('users/42')
        ->andReturn([
            'id' => '42',
            'login' => 'jdoe',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'email' => 'john@example.com',
            'admin' => '0',
            'status' => '1',
            'api_key' => 'dolibarr-side-key',
        ]);

    $response = $this->signIn($this->admin)
        ->postJson('/api/users', ['dolibarr_id' => 42, 'login' => 'forged', 'is_admin' => true])
        ->assertCreated()
        ->assertJsonPath('data.dolibarr_id', 42)
        ->assertJsonPath('data.login', 'jdoe')
        ->assertJsonPath('data.name', 'John Doe')
        ->assertJsonPath('data.email', 'john@example.com')
        ->assertJsonPath('data.is_admin', false)
        ->assertJsonPath('data.can_use', true)
        ->assertJsonPath('data.can_write', false)
        ->assertJsonPath('data.can_delete', false)
        ->assertJsonPath('data.can_sql', false)
        ->assertJsonPath('data.can_accounting', false)
        ->assertJsonPath('data.has_api_key', false);

    $this->assertNoSecrets($response, 'dolibarr-side-key');
    expect(User::query()->where('dolibarr_id', 42)->sole()->api_key)->toBeNull();
});

it('refuses to register a user twice', function () {
    User::factory()->create(['dolibarr_id' => 42]);
    $this->clientFor($this->admin)->shouldNotReceive('get');

    $this->signIn($this->admin)
        ->postJson('/api/users', ['dolibarr_id' => 42])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('dolibarr_id');
});

it('refuses a user unknown to Dolibarr', function () {
    $this->clientFor($this->admin)
        ->shouldReceive('get')
        ->with('users/99')
        ->andThrow(new DolibarrApiException('User not found', 404));

    $this->signIn($this->admin)
        ->postJson('/api/users', ['dolibarr_id' => 99])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('dolibarr_id');

    expect(User::query()->where('dolibarr_id', 99)->exists())->toBeFalse();
});

it('answers 502 when Dolibarr fails while registering a user', function () {
    $this->clientFor($this->admin)
        ->shouldReceive('get')
        ->andThrow(new DolibarrApiException('Server error', 500));

    $this->signIn($this->admin)
        ->postJson('/api/users', ['dolibarr_id' => 5])
        ->assertStatus(502)
        ->assertJsonStructure(['message']);
});

it('validates the Dolibarr id', function (mixed $id) {
    $this->clientFor($this->admin)->shouldNotReceive('get');

    $this->signIn($this->admin)
        ->postJson('/api/users', ['dolibarr_id' => $id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('dolibarr_id');
})->with([
    'missing' => null,
    'not a number' => 'abc',
    'zero' => 0,
]);

it('changes the permissions of a user', function () {
    $user = User::factory()->create(['can_use' => true, 'can_write' => false, 'can_sql' => false, 'can_accounting' => false, 'api_key' => 'user-key']);

    $response = $this->signIn($this->admin)
        ->patchJson("/api/users/{$user->id}", ['can_write' => true, 'can_sql' => true, 'login' => 'forged', 'is_admin' => true])
        ->assertOk()
        ->assertJsonPath('data.can_use', true)
        ->assertJsonPath('data.can_write', true)
        ->assertJsonPath('data.can_sql', true)
        ->assertJsonPath('data.can_accounting', false)
        ->assertJsonPath('data.is_admin', false)
        ->assertJsonPath('data.login', $user->login);

    $this->assertNoSecrets($response, 'user-key');

    $this->signIn($this->admin)
        ->patchJson("/api/users/{$user->id}", ['can_use' => false, 'can_accounting' => true])
        ->assertOk()
        ->assertJsonPath('data.can_use', false)
        ->assertJsonPath('data.can_write', true)
        ->assertJsonPath('data.can_accounting', true);

    expect($user->fresh())
        ->can_use->toBeFalse()
        ->can_write->toBeTrue()
        ->can_sql->toBeTrue()
        ->can_accounting->toBeTrue()
        ->is_admin->toBeFalse();
});

it('grants and withdraws the delete permission independently of the write permission', function () {
    $user = User::factory()->create(['can_use' => true, 'can_write' => false, 'api_key' => 'user-key'])->refresh();

    expect($user->can_delete)->toBeFalse();

    $this->signIn($this->admin)
        ->patchJson("/api/users/{$user->id}", ['can_delete' => true])
        ->assertOk()
        ->assertJsonPath('data.can_delete', true)
        ->assertJsonPath('data.can_write', false);

    $this->signIn($this->admin)
        ->patchJson("/api/users/{$user->id}", ['can_write' => true, 'can_delete' => false])
        ->assertOk()
        ->assertJsonPath('data.can_delete', false)
        ->assertJsonPath('data.can_write', true);

    $this->signIn($this->admin)
        ->patchJson("/api/users/{$user->id}", ['can_use' => false, 'can_delete' => true])
        ->assertOk()
        ->assertJsonPath('data.can_use', false)
        ->assertJsonPath('data.can_delete', true);

    expect($user->fresh())
        ->can_delete->toBeTrue()
        ->can_write->toBeTrue()
        ->can_use->toBeFalse();
});

it('only accepts booleans as permissions', function (string $field) {
    $user = User::factory()->create();

    $this->signIn($this->admin)
        ->patchJson("/api/users/{$user->id}", [$field => 'yes please'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with(['can_use', 'can_write', 'can_delete', 'can_sql', 'can_accounting']);

it('answers 404 for an unknown user', function () {
    $this->signIn($this->admin)->patchJson('/api/users/999', ['can_write' => true])->assertNotFound();
    $this->signIn($this->admin)->deleteJson('/api/users/999')->assertNotFound();
});

it('deletes a user', function () {
    $user = User::factory()->create();

    $this->signIn($this->admin)->deleteJson("/api/users/{$user->id}")->assertNoContent();

    expect($user->fresh())->toBeNull();
});

it('keeps administrators from deleting themselves', function () {
    $this->signIn($this->admin)
        ->deleteJson("/api/users/{$this->admin->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user');

    expect($this->admin->fresh())->not->toBeNull();
});
