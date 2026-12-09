<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Mcp\McpContext;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

const MCP_KEY = 'f3a9c1d2e4b5a6978877665544332211';

beforeEach(function () {
    $this->fakeDolibarr();

    app(Settings::class)->set(Settings::DOLIBARR_URL, 'https://erp.example.test/api/index.php');

    $this->resolver = Mockery::mock(IdentityResolver::class);
    $this->app->instance(IdentityResolver::class, $this->resolver);

    $this->factory = Mockery::mock(DolibarrClientFactory::class);
    $this->factory->shouldReceive('forUser')->andReturn($this->dolibarr)->byDefault();
    $this->app->instance(DolibarrClientFactory::class, $this->factory);

    $this->logged = [];
    Event::listen(MessageLogged::class, fn(MessageLogged $event) => $this->logged[] = $event->message . json_encode($event->context));
});

afterEach(function () {
    expect(implode("\n", $this->logged))->not->toContain(MCP_KEY);
});

/**
 * Send one JSON-RPC message to the MCP endpoint.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $params
 */
function mcpCall(array $headers = ['Authorization' => 'Bearer ' . MCP_KEY], string $method = 'tools/list', array $params = []): TestResponse
{
    return test()->postJson('/mcp', array_filter([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => $params,
    ]), $headers);
}

/**
 * Expect the resolver to be asked about the test key.
 *
 * @param  DolibarrIdentity|Throwable  $answer
 */
function mcpKeyResolvesTo(mixed $answer, bool $fresh = false): void
{
    $expectation = test()->resolver->shouldReceive('resolve')->once()->with(MCP_KEY, null, $fresh);

    $answer instanceof Throwable ? $expectation->andThrow($answer) : $expectation->andReturn($answer);
}

it('answers 503 until the server is installed', function () {
    app(Settings::class)->set(Settings::DOLIBARR_URL, null);
    $this->resolver->shouldNotReceive('resolve');

    mcpCall()->assertStatus(503);
});

it('challenges a request without a key', function () {
    $this->resolver->shouldNotReceive('resolve');

    $response = mcpCall([])->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))->toStartWith('Bearer ');
});

it('accepts a stored key sent as a bearer token', function () {
    $user = $this->mcpUser(['api_key' => MCP_KEY]);
    mcpKeyResolvesTo($this->identityOf($user, ['societe.lire']));

    mcpCall()->assertOk()->assertJsonFragment(['name' => 'get_customers']);
});

it('accepts a stored key sent in the DOLAPIKEY header', function () {
    $user = $this->mcpUser(['api_key' => MCP_KEY]);
    mcpKeyResolvesTo($this->identityOf($user, ['facture.lire']));

    mcpCall(['DOLAPIKEY' => MCP_KEY])->assertOk()->assertJsonFragment(['name' => 'get_invoices']);
});

it('stores the key of a pre-authorised user on first connection', function () {
    $user = $this->mcpUser(['api_key' => null]);
    mcpKeyResolvesTo($this->identityOf($user, ['societe.lire']), fresh: true);

    mcpCall()->assertOk();

    $user->refresh();

    expect($user->api_key)->toBe(MCP_KEY)
        ->and($user->api_key_hash)->toBe(User::hashApiKey(MCP_KEY));
});

it('replaces the stored key when the user presents a new one', function () {
    $user = $this->mcpUser(['api_key' => 'previous-key']);
    mcpKeyResolvesTo($this->identityOf($user), fresh: true);

    mcpCall()->assertOk();

    expect($user->refresh()->api_key)->toBe(MCP_KEY);
});

it('refuses a valid key whose owner has no local record', function () {
    mcpKeyResolvesTo(new DolibarrIdentity(999, 'stranger', null, null, false, ['societe.lire']), fresh: true);

    mcpCall()->assertForbidden();

    expect(User::query()->count())->toBe(0);
});

it('refuses a key Dolibarr rejects', function () {
    mcpKeyResolvesTo(new InvalidApiKeyException('Unauthorized', 401), fresh: true);

    $response = mcpCall()->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))->toStartWith('Bearer ');
});

it('refuses the encrypted form of a key without asking Dolibarr', function (string $key) {
    $this->resolver->shouldNotReceive('resolve');

    mcpCall(['Authorization' => 'Bearer ' . $key])
        ->assertUnauthorized()
        ->assertJsonPath('message', fn(string $message) => str_starts_with($message, 'This is the encrypted form in which Dolibarr stores the key'));

    mcpCall(['DOLAPIKEY' => $key])->assertUnauthorized();
})->with('encrypted api keys');

it('refuses a known key Dolibarr no longer accepts', function () {
    $this->mcpUser(['api_key' => MCP_KEY]);
    mcpKeyResolvesTo(new InvalidApiKeyException('Unauthorized', 401));

    mcpCall()->assertUnauthorized();
});

it('answers 403 when the owner of the key may not read their own record', function () {
    mcpKeyResolvesTo(new IdentityForbiddenException('Forbidden', 403), fresh: true);

    mcpCall()->assertForbidden();
});

it('answers 502 when Dolibarr cannot be reached', function () {
    mcpKeyResolvesTo(new DolibarrApiException('Connection refused'), fresh: true);

    mcpCall()->assertStatus(502);
});

it('refuses a user without the use permission', function () {
    $user = $this->mcpUser(['api_key' => MCP_KEY, 'can_use' => false]);
    mcpKeyResolvesTo($this->identityOf($user, ['societe.lire']));

    mcpCall()->assertForbidden();
});

it('does not store the key of a user without the use permission', function () {
    $user = $this->mcpUser(['api_key' => null, 'can_use' => false]);
    mcpKeyResolvesTo($this->identityOf($user), fresh: true);

    mcpCall()->assertForbidden();

    expect($user->refresh()->api_key)->toBeNull();
});

it('refuses a stored key that resolves to another Dolibarr user', function () {
    $this->mcpUser(['api_key' => MCP_KEY, 'dolibarr_id' => 5]);
    mcpKeyResolvesTo(new DolibarrIdentity(6, 'other', null, null, false, []));

    mcpCall()->assertForbidden();
});

it('keeps the local record in step with Dolibarr', function () {
    $user = $this->mcpUser(['api_key' => MCP_KEY, 'login' => 'old', 'name' => 'Old', 'email' => 'old@example.test', 'is_admin' => false]);
    mcpKeyResolvesTo(new DolibarrIdentity($user->dolibarr_id, 'jdoe', 'Jane Doe', 'jane@example.test', true, []));

    mcpCall()->assertOk();

    expect($user->refresh()->only(['login', 'name', 'email', 'is_admin']))->toBe([
        'login' => 'jdoe',
        'name' => 'Jane Doe',
        'email' => 'jane@example.test',
        'is_admin' => true,
    ]);
});

it('records the last visit at most once a minute', function () {
    $this->freezeSecond();
    $user = $this->mcpUser(['api_key' => MCP_KEY]);
    $this->resolver->shouldReceive('resolve')->andReturn($this->identityOf($user));
    $first = now();

    mcpCall()->assertOk();
    expect($user->refresh()->last_seen_at->equalTo($first))->toBeTrue();

    $this->travel(30)->seconds();
    mcpCall()->assertOk();
    expect($user->refresh()->last_seen_at->equalTo($first))->toBeTrue();

    $this->travel(2)->minutes();
    mcpCall()->assertOk();
    expect($user->refresh()->last_seen_at->equalTo(now()))->toBeTrue();
});

it('runs tools with a client bound to the authenticated user', function () {
    $user = $this->mcpUser(['api_key' => MCP_KEY]);
    mcpKeyResolvesTo($this->identityOf($user, ['societe.lire']));
    $this->factory->shouldReceive('forUser')->once()->withArgs(fn(User $given) => $given->is($user))->andReturn($this->dolibarr);
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => 1]]);

    mcpCall(method: 'tools/call', params: ['name' => 'get_customers', 'arguments' => []])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.content.0.text', '{"count":1,"page":1,"items":[{"id":1}]}');

    expect($this->dolibarr->calls)->toHaveCount(1)
        ->and(auth()->user()?->is($user))->toBeTrue()
        ->and(McpContext::current())->toBeNull();
});

it('refuses over HTTP a tool the user may not see', function () {
    $user = $this->mcpUser(['api_key' => MCP_KEY, 'can_write' => false]);
    mcpKeyResolvesTo($this->identityOf($user, ['societe.lire', 'societe.creer']));

    mcpCall(method: 'tools/call', params: ['name' => 'create_customer', 'arguments' => ['name' => 'Acme']])
        ->assertJsonPath('error.code', -32602)
        ->assertJsonPath('error.message', 'Tool [create_customer] not found.');

    expect($this->dolibarr->calls)->toBe([]);
});
