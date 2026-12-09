<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Models\User;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installServer();
    $this->admin = User::factory()->admin()->create(['dolibarr_id' => 1, 'login' => 'admin', 'api_key' => 'admin-key']);
});

it('lists the Dolibarr users with their registration state', function () {
    $this->clientFor($this->admin)
        ->shouldReceive('get')
        ->once()
        ->with('users', ['sortfield' => 't.login', 'sortorder' => 'ASC', 'limit' => 0])
        ->andReturn([
            ['id' => '1', 'login' => 'admin', 'firstname' => 'Ada', 'lastname' => 'Min', 'email' => 'ada@example.com', 'admin' => '1', 'status' => '1', 'api_key' => 'dolibarr-side-key'],
            ['id' => '8', 'login' => 'jdoe', 'firstname' => '', 'lastname' => 'Doe', 'email' => '', 'admin' => '0', 'statut' => '0'],
        ]);

    $response = $this->signIn($this->admin)
        ->getJson('/api/dolibarr-users')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['dolibarr_id' => 1, 'login' => 'admin', 'name' => 'Ada Min', 'email' => 'ada@example.com', 'is_admin' => true, 'active' => true, 'registered' => true],
            ['dolibarr_id' => 8, 'login' => 'jdoe', 'name' => 'Doe', 'email' => null, 'is_admin' => false, 'active' => false, 'registered' => false],
        ]]);

    $this->assertNoSecrets($response, 'admin-key', 'dolibarr-side-key');
});

it('accepts the Dolibarr records as objects', function () {
    $this->clientFor($this->admin)
        ->shouldReceive('get')
        ->andReturn([(object) ['id' => '8', 'login' => 'jdoe', 'admin' => '0', 'status' => '1']]);

    $this->signIn($this->admin)
        ->getJson('/api/dolibarr-users')
        ->assertOk()
        ->assertJsonPath('data.0.dolibarr_id', 8)
        ->assertJsonPath('data.0.active', true)
        ->assertJsonPath('data.0.name', null);
});

it('answers 502 when Dolibarr cannot be queried', function () {
    $this->clientFor($this->admin)
        ->shouldReceive('get')
        ->andThrow(new DolibarrApiException('Forbidden', 403));

    $this->signIn($this->admin)
        ->getJson('/api/dolibarr-users')
        ->assertStatus(502)
        ->assertJsonStructure(['message']);
});
