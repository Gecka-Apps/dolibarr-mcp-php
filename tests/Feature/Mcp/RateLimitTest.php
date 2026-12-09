<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Support\Settings;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();

    app(Settings::class)->set(Settings::DOLIBARR_URL, 'https://erp.example.test/api/index.php');

    $this->resolver = Mockery::mock(IdentityResolver::class);
    $this->app->instance(IdentityResolver::class, $this->resolver);

    $this->factory = Mockery::mock(DolibarrClientFactory::class);
    $this->factory->shouldReceive('forUser')->andReturn($this->dolibarr)->byDefault();
    $this->app->instance(DolibarrClientFactory::class, $this->factory);

    config(['mcp.rate_limits.failed_keys' => 3]);
});

/**
 * Send tools/list to the MCP endpoint with the given API key, if any.
 */
function mcpListWithKey(?string $key): TestResponse
{
    return test()->postJson(
        '/mcp',
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
        $key === null ? [] : ['Authorization' => 'Bearer ' . $key],
    );
}

it('throttles failed attempts with unknown keys per address', function () {
    $this->resolver->shouldReceive('resolve')->times(3)->andThrow(new InvalidApiKeyException('Unauthorized', 401));

    foreach (range(1, 3) as $attempt) {
        mcpListWithKey("guess-{$attempt}")->assertUnauthorized();
    }

    $response = mcpListWithKey('guess-4')
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('message', 'Too many failed attempts.');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($response->headers->has('WWW-Authenticate'))->toBeFalse();
});

it('lets a known key through while its address is throttled', function () {
    $user = $this->mcpUser(['api_key' => 'known-key']);
    $this->resolver->shouldReceive('resolve')->with('known-key', null, false)->andReturn($this->identityOf($user));
    $this->resolver->shouldReceive('resolve')->times(3)->andThrow(new InvalidApiKeyException('Unauthorized', 401));

    foreach (range(1, 3) as $attempt) {
        mcpListWithKey("guess-{$attempt}")->assertUnauthorized();
    }

    mcpListWithKey('guess-4')->assertStatus(429);
    mcpListWithKey('known-key')->assertOk();
});

it('counts a valid key whose owner is not registered as a failure', function () {
    $this->resolver->shouldReceive('resolve')->times(3)->andReturn(new DolibarrIdentity(999, 'stranger', null, null, false, []));

    foreach (range(1, 3) as $attempt) {
        mcpListWithKey("stranger-{$attempt}")->assertForbidden();
    }

    mcpListWithKey('stranger-4')->assertStatus(429);
});

it('does not count requests without credentials or a Dolibarr outage', function () {
    $this->resolver->shouldReceive('resolve')->times(4)->andThrow(new DolibarrApiException('Connection refused'));

    foreach (range(1, 4) as $attempt) {
        mcpListWithKey(null)->assertUnauthorized();
        mcpListWithKey("key-{$attempt}")->assertStatus(502);
    }
});

it('lets unknown keys through again after a minute', function () {
    $this->resolver->shouldReceive('resolve')->times(4)->andThrow(new InvalidApiKeyException('Unauthorized', 401));

    foreach (range(1, 3) as $attempt) {
        mcpListWithKey("guess-{$attempt}")->assertUnauthorized();
    }

    mcpListWithKey('guess-4')->assertStatus(429);

    $this->travel(61)->seconds();

    mcpListWithKey('guess-5')->assertUnauthorized();
});

it('limits authenticated requests per user', function () {
    config(['mcp.rate_limits.requests' => 2]);
    $user = $this->mcpUser(['api_key' => 'first-key']);
    $other = $this->mcpUser(['api_key' => 'second-key']);
    $this->resolver->shouldReceive('resolve')->with('first-key', null, false)->andReturn($this->identityOf($user));
    $this->resolver->shouldReceive('resolve')->with('second-key', null, false)->andReturn($this->identityOf($other));

    mcpListWithKey('first-key')->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
    mcpListWithKey('first-key')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');

    $response = mcpListWithKey('first-key')
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertJsonPath('message', 'Too many requests.');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);

    mcpListWithKey('second-key')->assertOk();
});

it('answers JSON to a throttled client that does not ask for it', function () {
    config(['mcp.rate_limits.requests' => 1]);
    $user = $this->mcpUser(['api_key' => 'first-key']);
    $this->resolver->shouldReceive('resolve')->andReturn($this->identityOf($user));
    $call = fn() => $this->call('POST', '/mcp', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer first-key',
        'HTTP_ACCEPT' => '*/*',
        'CONTENT_TYPE' => 'application/json',
    ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));

    $call()->assertOk();
    $call()->assertStatus(429)->assertHeader('Content-Type', 'application/json');
});

it('limits client registrations per address', function () {
    config(['mcp.rate_limits.registrations' => 2]);
    $register = fn() => $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ]);

    $register()->assertCreated();
    $register()->assertCreated();

    $response = $register()
        ->assertStatus(429)
        ->assertJsonPath('error', 'temporarily_unavailable');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(60);
});
