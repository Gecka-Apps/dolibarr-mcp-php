<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Models\User;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installCode = $this->useInstallCode();
});

it('reports a server that is not installed and creates its installation code', function () {
    $response = $this->getJson('/api/status')
        ->assertOk()
        ->assertExactJson(['version' => config('app.version'), 'installed' => false, 'authenticated' => false]);

    expect(is_file($this->installCode->path()))->toBeTrue();
    $this->assertNoSecrets($response, $this->installCodeOf($this->installCode));
});

it('reports an installed server and an anonymous visitor', function () {
    $this->installServer();

    $this->getJson('/api/status')
        ->assertOk()
        ->assertExactJson(['version' => config('app.version'), 'installed' => true, 'authenticated' => false]);

    expect(is_file($this->installCode->path()))->toBeFalse();
});

it('reports a signed-in user', function () {
    $this->installServer();

    $this->actingAs(User::factory()->create())
        ->getJson('/api/status')
        ->assertOk()
        ->assertExactJson(['version' => config('app.version'), 'installed' => true, 'authenticated' => true]);
});
