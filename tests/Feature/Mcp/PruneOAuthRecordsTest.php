<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->freezeSecond();
    app(Settings::class)->set(Settings::DOLIBARR_URL, 'https://erp.example.test/api/index.php');
    $this->user = User::factory()->create();
});

/**
 * Insert a client registered the given number of hours ago.
 */
function pruneTestClient(string $name, int $hoursAgo = 48, ?User $owner = null): string
{
    $id = (string) Str::uuid();

    DB::table('oauth_clients')->insert([
        'id' => $id,
        'owner_type' => $owner ? $owner::class : null,
        'owner_id' => $owner?->id,
        'name' => $name,
        'redirect_uris' => '["https://claude.ai/api/mcp/auth_callback"]',
        'grant_types' => '["authorization_code","refresh_token"]',
        'revoked' => false,
        'created_at' => now()->subHours($hoursAgo),
        'updated_at' => now()->subHours($hoursAgo),
    ]);

    return $id;
}

/**
 * Insert an access token, with a refresh token when $refreshExpiresIn is
 * given. Lifetimes are in hours from now, negative when past.
 */
function pruneTestToken(string $clientId, int $expiresIn, bool $revoked = false, ?int $refreshExpiresIn = null, bool $refreshRevoked = false): string
{
    $id = Str::random(80);

    DB::table('oauth_access_tokens')->insert([
        'id' => $id,
        'user_id' => test()->user->id,
        'client_id' => $clientId,
        'scopes' => '["mcp:use"]',
        'revoked' => $revoked,
        'created_at' => now(),
        'updated_at' => now(),
        'expires_at' => now()->addHours($expiresIn),
    ]);

    if ($refreshExpiresIn !== null) {
        DB::table('oauth_refresh_tokens')->insert([
            'id' => Str::random(80),
            'access_token_id' => $id,
            'revoked' => $refreshRevoked,
            'expires_at' => now()->addHours($refreshExpiresIn),
        ]);
    }

    return $id;
}

/**
 * Insert an authorization code expiring in the given number of minutes.
 */
function pruneTestCode(string $clientId, int $expiresIn): string
{
    $id = Str::random(80);

    DB::table('oauth_auth_codes')->insert([
        'id' => $id,
        'user_id' => test()->user->id,
        'client_id' => $clientId,
        'scopes' => '["mcp:use"]',
        'revoked' => false,
        'expires_at' => now()->addMinutes($expiresIn),
    ]);

    return $id;
}

/**
 * A request to the token endpoint, which prunes after answering.
 */
function pruneTestTrigger(): void
{
    test()->postJson('/oauth/token', ['grant_type' => 'authorization_code'])->assertStatus(400);
}

it('deletes dead tokens and codes and the clients left without any', function () {
    $abandoned = pruneTestClient('abandoned');
    $recent = pruneTestClient('recent', hoursAgo: 1);
    $owned = pruneTestClient('owned', owner: $this->user);

    $live = pruneTestClient('live');
    $liveToken = pruneTestToken($live, expiresIn: 1, refreshExpiresIn: 720);

    $refreshable = pruneTestClient('refreshable');
    $expiredToken = pruneTestToken($refreshable, expiresIn: -5, refreshExpiresIn: 700);
    $revokedToken = pruneTestToken($refreshable, expiresIn: 1, revoked: true, refreshExpiresIn: 700);

    $dead = pruneTestClient('dead');
    pruneTestToken($dead, expiresIn: -1, refreshExpiresIn: -1);
    pruneTestToken($dead, expiresIn: 1, revoked: true, refreshExpiresIn: 700, refreshRevoked: true);
    pruneTestToken($dead, expiresIn: -800);
    pruneTestCode($dead, expiresIn: -1);

    $pending = pruneTestClient('pending');
    $pendingCode = pruneTestCode($pending, expiresIn: 5);

    pruneTestTrigger();

    expect(DB::table('oauth_clients')->orderBy('name')->pluck('name')->all())
        ->toBe(['live', 'owned', 'pending', 'recent', 'refreshable'])
        ->and(DB::table('oauth_access_tokens')->orderBy('id')->pluck('id')->all())
        ->toBe(collect([$liveToken, $expiredToken, $revokedToken])->sort()->values()->all())
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(3)
        ->and(DB::table('oauth_auth_codes')->pluck('id')->all())->toBe([$pendingCode]);
});

it('prunes at most once a day', function () {
    pruneTestTrigger();
    pruneTestClient('abandoned');

    pruneTestTrigger();
    expect(DB::table('oauth_clients')->count())->toBe(1);

    $this->travel(1)->days();
    $this->travel(1)->seconds();

    pruneTestTrigger();
    expect(DB::table('oauth_clients')->count())->toBe(0);
});

it('prunes after a client registration', function () {
    pruneTestClient('abandoned');

    $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ])->assertCreated();

    expect(DB::table('oauth_clients')->pluck('name')->all())->toBe(['Claude']);
});
