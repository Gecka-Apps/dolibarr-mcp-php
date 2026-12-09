<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Mcp\McpContext;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

const OAUTH_REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

beforeEach(function () {
    $this->fakeDolibarr();

    app(Settings::class)->set(Settings::DOLIBARR_URL, 'https://erp.example.test/api/index.php');

    $this->resolver = Mockery::mock(IdentityResolver::class);
    $this->app->instance(IdentityResolver::class, $this->resolver);

    $this->factory = Mockery::mock(DolibarrClientFactory::class);
    $this->factory->shouldReceive('forUser')->andReturn($this->dolibarr)->byDefault();
    $this->app->instance(DolibarrClientFactory::class, $this->factory);
});

/**
 * Register a public client through dynamic client registration.
 */
function registerOAuthClient(): string
{
    return test()->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => [OAUTH_REDIRECT_URI],
    ])->assertCreated()->json('client_id');
}

/**
 * Authorization request parameters with a fresh PKCE pair.
 *
 * @return array{verifier: string, query: array<string, string>}
 */
function oauthAuthorizationRequest(string $clientId): array
{
    $verifier = Str::random(64);

    return [
        'verifier' => $verifier,
        'query' => [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => OAUTH_REDIRECT_URI,
            'scope' => 'mcp:use',
            'state' => 'opaque-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ],
    ];
}

/**
 * Run the authorization code flow as the user and return the token
 * endpoint's answer.
 *
 * @return array{token_type: string, expires_in: int, access_token: string, refresh_token: string}
 */
function issueOAuthTokens(User $user): array
{
    $clientId = registerOAuthClient();
    ['verifier' => $verifier, 'query' => $query] = oauthAuthorizationRequest($clientId);

    test()->resolver->shouldReceive('resolve')->once()->with($user->api_key, null, true)
        ->andReturn(new DolibarrIdentity($user->dolibarr_id, $user->login, $user->name, $user->email, false, []));
    test()->actingAs($user)->get('/oauth/authorize?' . http_build_query($query))->assertOk();

    $location = test()->post('/oauth/authorize', [
        'auth_token' => session('authToken'),
        'client_id' => $clientId,
    ])->assertRedirect()->headers->get('Location');

    expect($location)->toStartWith(OAUTH_REDIRECT_URI . '?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
    expect($params['state'])->toBe('opaque-state');

    return test()->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => OAUTH_REDIRECT_URI,
        'code_verifier' => $verifier,
        'code' => $params['code'],
    ])->assertOk()->json();
}

/**
 * Send tools/list to the MCP endpoint with an access token.
 */
function mcpWithToken(string $token): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => 'Bearer ' . $token,
    ]);
}

/**
 * WWW-Authenticate header that leads a client to the OAuth flow.
 */
function oauthChallenge(): string
{
    return 'Bearer realm="mcp", resource_metadata="' . url('/.well-known/oauth-protected-resource/mcp') . '"';
}

it('publishes the protected resource metadata of the MCP endpoint', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertExactJson([
            'resource' => url('/mcp'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => ['mcp:use'],
        ]);
});

it('publishes the authorization server metadata', function () {
    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('issuer', url('/'))
        ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
        ->assertJsonPath('token_endpoint', url('/oauth/token'))
        ->assertJsonPath('registration_endpoint', url('/oauth/register'))
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token']);
});

it('points an unauthenticated client to the resource metadata', function () {
    $this->resolver->shouldNotReceive('resolve');

    $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))->toBe(oauthChallenge());
});

it('registers a public client', function () {
    $response = $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => [OAUTH_REDIRECT_URI],
    ])
        ->assertCreated()
        ->assertJsonPath('redirect_uris', [OAUTH_REDIRECT_URI])
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->assertJsonPath('scope', 'mcp:use');

    $client = Passport::client()->newQuery()->findOrFail($response->json('client_id'));

    expect($client->name)->toBe('Claude')
        ->and($client->secret)->toBeNull()
        ->and($client->grant_types)->toContain('authorization_code', 'refresh_token');
});

it('refuses a registration without a redirect URI', function () {
    $this->postJson('/oauth/register', ['client_name' => 'Claude'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    expect(Passport::client()->newQuery()->count())->toBe(0);
});

it('sends a guest to the sign-in page and back to the authorization request', function () {
    ['query' => $query] = oauthAuthorizationRequest(registerOAuthClient());
    $uri = '/oauth/authorize?' . http_build_query($query);

    $this->get($uri)->assertRedirect(url('/login') . '?redirect=' . urlencode($uri));
});

it('shows the consent screen in the application locale', function () {
    $user = $this->mcpUser(['login' => 'jdoe', 'name' => 'Jane Doe']);
    ['query' => $query] = oauthAuthorizationRequest(registerOAuthClient());
    $this->resolver->shouldReceive('resolve')->with($user->api_key, null, true)->andReturn($this->identityOf($user));

    $this->actingAs($user)->get('/oauth/authorize?' . http_build_query($query))
        ->assertOk()
        ->assertSeeText('Authorize Claude')
        ->assertSeeText('Jane Doe')
        ->assertSeeTextInOrder(['Once authorized, you will be sent to', 'claude.ai', OAUTH_REDIRECT_URI])
        ->assertDontSeeText('an application on this computer')
        ->assertHeader('X-Frame-Options', 'DENY');

    $this->actingAs($user)->withHeader('Accept-Language', 'fr-FR,fr;q=0.9,en;q=0.8')->get('/oauth/authorize?' . http_build_query($query))
        ->assertOk()
        ->assertSee('<html lang="fr">', false)
        ->assertSeeText('Autoriser Claude')
        ->assertSeeText('Une fois l’autorisation donnée, vous serez envoyé vers')
        ->assertSeeText('Connecté en tant que')
        ->assertSeeText('Ce n’est pas vous ? Utiliser un autre compte');
});

it('shows the consent screen in the language chosen in the interface over the browser one', function () {
    $user = $this->mcpUser();
    ['query' => $query] = oauthAuthorizationRequest(registerOAuthClient());
    $this->resolver->shouldReceive('resolve')->with($user->api_key, null, true)->andReturn($this->identityOf($user));

    $this->actingAs($user)
        ->withUnencryptedCookie('locale', 'fr')
        ->withHeader('Accept-Language', 'en-US,en')
        ->get('/oauth/authorize?' . http_build_query($query))
        ->assertOk()
        ->assertSeeText('Autoriser Claude');
});

it('offers to switch account on the consent screen and resumes the authorization after sign-in', function () {
    $user = $this->mcpUser(['login' => 'jdoe']);
    ['query' => $query] = oauthAuthorizationRequest(registerOAuthClient());
    $uri = '/oauth/authorize?' . http_build_query($query);
    $this->resolver->shouldReceive('resolve')->with($user->api_key, null, true)->andReturn($this->identityOf($user));

    $this->actingAs($user)->get($uri)
        ->assertOk()
        ->assertSee('action="' . url('/oauth/authorize/switch') . '"', false)
        ->assertSee('name="redirect" value="' . e($uri) . '"', false);

    $this->post('/oauth/authorize/switch', ['redirect' => $uri])
        ->assertRedirect(url('/login') . '?redirect=' . urlencode($uri));

    $this->assertGuest('web');
});

it('only resumes an authorization request of this server after a switch of account', function (string $redirect) {
    $user = $this->mcpUser();

    $this->actingAs($user)
        ->from('/oauth/authorize?client_id=x')
        ->post('/oauth/authorize/switch', ['redirect' => $redirect])
        ->assertRedirect('/oauth/authorize?client_id=x')
        ->assertSessionHasErrors('redirect');

    $this->assertAuthenticatedAs($user, 'web');
})->with([
    'another site' => 'https://evil.example.net/oauth/authorize?x=1',
    'protocol-relative' => '//evil.example.net/oauth/authorize?x=1',
    'another page' => '/settings',
    'missing' => '',
]);

it('refuses a switch of account without the CSRF token', function () {
    $user = $this->mcpUser();
    $this->app['env'] = 'production';

    $this->actingAs($user)
        ->post('/oauth/authorize/switch', ['redirect' => '/oauth/authorize?client_id=x'])
        ->assertStatus(419);

    $this->assertAuthenticatedAs($user, 'web');
});

it('names the host a look-alike client sends the user to', function () {
    $user = $this->mcpUser();
    $this->resolver->shouldReceive('resolve')->with($user->api_key, null, true)->andReturn($this->identityOf($user));
    $redirect = 'https://claude.ai.example.net/callback';

    $clientId = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirect]])
        ->assertCreated()
        ->json('client_id');
    ['query' => $query] = oauthAuthorizationRequest($clientId);

    $this->actingAs($user)->get('/oauth/authorize?' . http_build_query(['redirect_uri' => $redirect] + $query))
        ->assertOk()
        ->assertSeeText('Authorize Claude')
        ->assertSeeTextInOrder(['you will be sent to', 'claude.ai.example.net', $redirect]);
});

it('says when a client sends the user back to this computer', function () {
    $user = $this->mcpUser();
    $this->resolver->shouldReceive('resolve')->with($user->api_key, null, true)->andReturn($this->identityOf($user));
    $redirect = 'http://127.0.0.1:33418/callback';

    $clientId = $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => [$redirect]])
        ->assertCreated()
        ->json('client_id');
    ['query' => $query] = oauthAuthorizationRequest($clientId);

    $this->actingAs($user)->get('/oauth/authorize?' . http_build_query(['redirect_uri' => $redirect] + $query))
        ->assertOk()
        ->assertSeeTextInOrder(['127.0.0.1:33418', 'an application on this computer']);
});

it('accepts HTTPS and loopback redirect URIs at registration', function (string $uri) {
    $this->postJson('/oauth/register', ['client_name' => 'Client', 'redirect_uris' => [$uri]])
        ->assertCreated()
        ->assertJsonPath('redirect_uris', [$uri]);
})->with([
    'https' => 'https://chatgpt.com/connector_platform_oauth_redirect',
    'localhost' => 'http://localhost:6274/oauth/callback',
    'IPv4 loopback' => 'http://127.0.0.1:33418/callback',
    'IPv6 loopback' => 'http://[::1]:8080/callback',
]);

it('refuses other redirect URIs at registration', function (string $uri) {
    $this->postJson('/oauth/register', ['client_name' => 'Client', 'redirect_uris' => [OAUTH_REDIRECT_URI, $uri]])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');

    expect(Passport::client()->newQuery()->count())->toBe(0);
})->with([
    'plain http' => 'http://claude.ai/callback',
    'http on a look-alike of localhost' => 'http://localhost.example.net/callback',
    'private-use scheme' => 'cursor://anysphere.cursor-mcp/oauth/callback',
    'javascript' => 'javascript://example.com/%0Aalert(1)',
    'credentials' => 'https://user:pass@example.com/callback',
]);

it('narrows the redirect URIs to the configured prefixes', function () {
    config(['mcp.redirect_domains' => ['https://claude.ai', 'http://localhost']]);

    $this->postJson('/oauth/register', ['redirect_uris' => [OAUTH_REDIRECT_URI]])->assertCreated();
    $this->postJson('/oauth/register', ['redirect_uris' => ['http://127.0.0.1:9000/cb']])->assertCreated();
    $this->postJson('/oauth/register', ['redirect_uris' => ['https://chatgpt.com/cb']])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_redirect_uri');
    $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai.example.net/cb']])
        ->assertStatus(400);
});

it('runs the authorization code flow with PKCE and serves MCP with the token', function () {
    $this->freezeSecond();
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);

    expect($tokens['token_type'])->toBe('Bearer')
        ->and($tokens['expires_in'])->toBe(3600)
        ->and($tokens['refresh_token'])->not->toBeEmpty();

    $this->resolver->shouldReceive('resolve')->once()->with($user->api_key)->andReturn($this->identityOf($user, ['societe.lire']));
    $this->factory->shouldReceive('forUser')->once()->withArgs(fn(User $given) => $given->is($user))->andReturn($this->dolibarr);

    mcpWithToken($tokens['access_token'])
        ->assertOk()
        ->assertJsonFragment(['name' => 'get_customers']);

    expect($user->refresh()->last_seen_at?->equalTo(now()))->toBeTrue()
        ->and(McpContext::current())->toBeNull();
});

it('swaps a refresh token for a new access token, once', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $clientId = DB::table('oauth_clients')->value('id');

    $refreshed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $tokens['refresh_token'],
    ])->assertOk()->json();

    expect($refreshed['access_token'])->not->toBe($tokens['access_token']);

    $this->resolver->shouldReceive('resolve')->andReturn($this->identityOf($user));
    mcpWithToken($refreshed['access_token'])->assertOk();

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $clientId,
        'refresh_token' => $tokens['refresh_token'],
    ])->assertStatus(400);
});

it('refuses consent to a user without the use permission', function () {
    $user = $this->mcpUser(['can_use' => false, 'login' => 'jdoe']);
    $clientId = registerOAuthClient();
    ['query' => $query] = oauthAuthorizationRequest($clientId);

    $this->actingAs($user)->get('/oauth/authorize?' . http_build_query($query))
        ->assertForbidden()
        ->assertSeeText('Your Dolibarr account jdoe has no access to this MCP server.');

    $this->actingAs($user)->post('/oauth/authorize', ['auth_token' => 'anything', 'client_id' => $clientId])
        ->assertForbidden();

    expect(DB::table('oauth_auth_codes')->count())->toBe(0);
});

it('refuses a token whose user lost the use permission', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $user->update(['can_use' => false]);
    $this->resolver->shouldNotReceive('resolve');

    mcpWithToken($tokens['access_token'])->assertForbidden();
});

it('refuses a token it did not issue', function () {
    $this->resolver->shouldNotReceive('resolve');
    $segment = fn(array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');
    $forged = $segment(['typ' => 'JWT', 'alg' => 'RS256']) . '.' . $segment(['sub' => '1', 'aud' => 'x']) . '.c2lnbmF0dXJl';

    $response = mcpWithToken($forged)->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))->toBe(oauthChallenge());
});

it('refuses a revoked token', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $this->resolver->shouldReceive('resolve')->once()->andReturn($this->identityOf($user));
    mcpWithToken($tokens['access_token'])->assertOk();

    Passport::token()->newQuery()->update(['revoked' => true]);

    mcpWithToken($tokens['access_token'])->assertUnauthorized();
});

it('drops the tokens of a deleted user', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $admin = $this->mcpUser(['is_admin' => true]);
    $this->resolver->shouldReceive('resolve')->with($admin->api_key, null, true)->andReturn($this->identityOf($admin, admin: true));
    $this->resolver->shouldNotReceive('resolve')->with($user->api_key);

    $this->actingAs($admin)->deleteJson("/api/users/{$user->id}")->assertNoContent();

    mcpWithToken($tokens['access_token'])->assertUnauthorized();

    expect(DB::table('oauth_access_tokens')->count())->toBe(0)
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(0);

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => DB::table('oauth_clients')->value('id'),
        'refresh_token' => $tokens['refresh_token'],
    ])->assertStatus(400);
});

it('asks for a new authorization when Dolibarr rejects the stored key', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $this->resolver->shouldReceive('resolve')->once()->with($user->api_key)->andThrow(new InvalidApiKeyException('Unauthorized', 401));

    $response = mcpWithToken($tokens['access_token'])->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))->toBe(oauthChallenge());
});

it('sends a user whose stored key stopped working back to the sign-in page, then completes the flow', function () {
    $user = $this->mcpUser(['api_key' => 'rotated-key']);
    $tokens = issueOAuthTokens($user);
    $clientId = DB::table('oauth_clients')->value('id');
    $this->resolver->shouldReceive('resolve')->with('rotated-key')->andThrow(new InvalidApiKeyException('Unauthorized', 401));
    $this->resolver->shouldReceive('resolve')->with('rotated-key', null, true)->andThrow(new InvalidApiKeyException('Unauthorized', 401));

    mcpWithToken($tokens['access_token'])->assertUnauthorized();

    // The client starts over in the same browser, still signed in.
    ['verifier' => $verifier, 'query' => $query] = oauthAuthorizationRequest($clientId);
    $uri = '/oauth/authorize?' . http_build_query($query);

    $this->get($uri)->assertRedirect(url('/login') . '?redirect=' . urlencode($uri));
    $this->assertGuest('web');
    expect(DB::table('oauth_auth_codes')->count())->toBe(1);

    $this->resolver->shouldReceive('resolve')->with('new-key', null, true)->andReturn($this->identityOf($user));
    $this->resolver->shouldReceive('resolve')->with('new-key')->andReturn($this->identityOf($user));
    $this->postJson('/api/auth/login', ['api_key' => 'new-key'])->assertOk();

    // The earlier token of this client is still valid, so Passport approves
    // without asking again.
    $location = $this->get($uri)->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(OAUTH_REDIRECT_URI . '?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

    $fresh = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => OAUTH_REDIRECT_URI,
        'code_verifier' => $verifier,
        'code' => $params['code'],
    ])->assertOk()->json();

    mcpWithToken($fresh['access_token'])->assertOk();
});

it('sends a user without a working stored key to the sign-in page before consent', function (?string $key, ?int $ownerOffset) {
    $user = $this->mcpUser(['api_key' => $key]);
    ['query' => $query] = oauthAuthorizationRequest(registerOAuthClient());
    $uri = '/oauth/authorize?' . http_build_query($query);

    if ($ownerOffset === null) {
        $this->resolver->shouldNotReceive('resolve');
    } else {
        $this->resolver->shouldReceive('resolve')->once()->with($key, null, true)
            ->andReturn(new DolibarrIdentity($user->dolibarr_id + $ownerOffset, 'other', null, null, false, []));
    }

    $this->actingAs($user)->get($uri)->assertRedirect(url('/login') . '?redirect=' . urlencode($uri));

    $this->assertGuest('web');
})->with([
    'no stored key' => [null, null],
    'key of another Dolibarr user' => ['reassigned-key', 1],
]);

it('keeps the session and shows an error when Dolibarr cannot be reached at authorization', function () {
    $user = $this->mcpUser();
    ['query' => $query] = oauthAuthorizationRequest(registerOAuthClient());
    $this->resolver->shouldReceive('resolve')->once()->with($user->api_key, null, true)->andThrow(new DolibarrApiException('Connection refused'));

    $this->actingAs($user)->get('/oauth/authorize?' . http_build_query($query))
        ->assertStatus(503)
        ->assertSeeText('Dolibarr cannot be reached.');

    $this->assertAuthenticatedAs($user, 'web');
    expect(session()->has('authToken'))->toBeFalse();
});

it('asks for a new authorization when no key is stored', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $user->update(['api_key' => null]);
    $this->resolver->shouldNotReceive('resolve');

    mcpWithToken($tokens['access_token'])->assertUnauthorized();
});

it('asks for a new authorization when the stored key belongs to someone else', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $this->resolver->shouldReceive('resolve')->once()->andReturn(new DolibarrIdentity($user->dolibarr_id + 1, 'other', null, null, false, []));

    mcpWithToken($tokens['access_token'])->assertUnauthorized();
});

it('answers 502 to a token when Dolibarr cannot be reached', function () {
    $user = $this->mcpUser();
    $tokens = issueOAuthTokens($user);
    $this->resolver->shouldReceive('resolve')->once()->andThrow(new DolibarrApiException('Connection refused'));

    mcpWithToken($tokens['access_token'])->assertStatus(502);
});

it('keeps the local record in step with Dolibarr on the token path', function () {
    $user = $this->mcpUser(['login' => 'old', 'is_admin' => false]);
    $key = $user->api_key;
    $tokens = issueOAuthTokens($user);
    $this->resolver->shouldReceive('resolve')->once()->andReturn(new DolibarrIdentity($user->dolibarr_id, 'jdoe', 'Jane Doe', 'jane@example.test', true, []));

    mcpWithToken($tokens['access_token'])->assertOk();

    expect($user->refresh()->only(['login', 'name', 'email', 'is_admin', 'api_key']))->toBe([
        'login' => 'jdoe',
        'name' => 'Jane Doe',
        'email' => 'jane@example.test',
        'is_admin' => true,
        'api_key' => $key,
    ]);
});

it('treats a dotted bearer that is not a JWT as a Dolibarr API key', function () {
    $user = $this->mcpUser(['api_key' => 'abc.def.ghi']);
    $this->resolver->shouldReceive('resolve')->once()->with('abc.def.ghi', null, false)->andReturn($this->identityOf($user));

    mcpWithToken('abc.def.ghi')->assertOk();
});
