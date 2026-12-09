<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Settings;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->query = [
        'response_type' => 'code',
        'client_id' => '01a22fde-0512-7266-a54d-dc8876e2df49',
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
    ];
});

afterEach(function () {
    Passport::$keyPath = null;
});

it('answers 503 on the OAuth endpoints until the server is installed', function (string $method, string $uri) {
    $this->json($method, $uri)
        ->assertStatus(503)
        ->assertExactJson([
            'error' => 'temporarily_unavailable',
            'error_description' => 'The server is not installed yet.',
        ]);
})->with([
    'protected resource metadata' => ['GET', '/.well-known/oauth-protected-resource/mcp'],
    'authorization server metadata' => ['GET', '/.well-known/oauth-authorization-server'],
    'registration' => ['POST', '/oauth/register'],
    'token' => ['POST', '/oauth/token'],
]);

it('registers no client before installation', function () {
    $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ])->assertStatus(503);

    expect(Passport::client()->newQuery()->count())->toBe(0);
});

it('shows a page instead of the consent screen before installation', function () {
    $this->get('/oauth/authorize?' . http_build_query($this->query))
        ->assertStatus(503)
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertSeeText('Service unavailable')
        ->assertSeeText('The server is not installed yet.');
});

it('shows a page instead of the consent screen when the signing keys are missing', function () {
    app(Settings::class)->set(Settings::DOLIBARR_URL, 'https://erp.example.test/api/index.php');
    config(['passport.private_key' => null, 'passport.public_key' => null]);
    Passport::loadKeysFrom(storage_path('framework/testing/missing-keys'));

    $this->get('/oauth/authorize?' . http_build_query($this->query))
        ->assertStatus(503)
        ->assertSeeText('The OAuth signing keys are missing.');

    $this->postJson('/oauth/token')->assertStatus(503);
});
