<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetInvoices;
use App\Models\User;
use Illuminate\Support\Arr;
use Mockery\MockInterface;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;
use Tests\Feature\Mcp\Support\FakeVersionResolver;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithDolibarr::class, InteractsWithMcp::class);

beforeEach(function () {
    $this->installServer();
    $this->fakeDolibarr();

    $this->mock(DolibarrClientFactory::class, function (MockInterface $mock): void {
        $mock->shouldReceive('forUser')->andReturn($this->dolibarr);
    });

    // The stored key of the user resolves, from the cache or not, to an
    // identity or to a failure.
    $this->resolveKeyTo = function (User $user, DolibarrIdentity|Throwable $result): void {
        $this->mock(IdentityResolver::class, function (MockInterface $mock) use ($user, $result): void {
            $expectation = $mock->shouldReceive('resolve')->with($user->api_key);

            $result instanceof Throwable ? $expectation->andThrow($result) : $expectation->andReturn($result);
        });
    };

    // Names tools/list gives the user holding the rights, on the version.
    $this->listedByServer = function (User $user, array $rights, ?DolibarrVersion $version = null): array {
        $this->actAsMcpUser($user, $rights, $version);
        $names = DolibarrServer::tools()->names();
        $this->app->forgetInstance(McpContext::class);

        return $names;
    };
});

it('lists the tools of the user with their description and domain', function () {
    $user = $this->mcpUser();
    $rights = ['facture.lire'];
    ($this->resolveKeyTo)($user, $this->identityOf($user, $rights));

    $tools = $this->signIn($user)->getJson('/api/tools')->assertOk()->json('data');

    $invoices = Arr::first($tools, fn(array $tool): bool => $tool['name'] === 'get_invoices');
    $definition = app(GetInvoices::class);

    expect($invoices)->toBe([
        'name' => 'get_invoices',
        'title' => $definition->title(),
        'description' => $definition->description(),
        'domain' => 'Invoices',
    ]);
});

it('lists exactly what tools/list lists for the same rights', function (array $permissions, array $rights) {
    $user = $this->mcpUser($permissions);
    ($this->resolveKeyTo)($user, $this->identityOf($user, $rights));

    $names = Arr::pluck($this->signIn($user)->getJson('/api/tools')->assertOk()->json('data'), 'name');

    expect($names)->toBe(($this->listedByServer)($user, $rights));
})->with([
    'no right' => [[], []],
    'reading invoices' => [[], ['facture.lire']],
    'writing invoices without the write permission' => [[], ['facture.lire', 'facture.creer']],
    'writing invoices' => [['can_write' => true], ['facture.lire', 'facture.creer', 'societe.lire']],
    'database tools' => [['can_sql' => true, 'can_accounting' => true], ['facture.lire', 'produit.lire', 'societe.client.voir', 'accounting.mouvements.lire']],
]);

it('follows the rights Dolibarr grants', function () {
    $user = $this->mcpUser();

    ($this->resolveKeyTo)($user, $this->identityOf($user));
    $without = Arr::pluck($this->signIn($user)->getJson('/api/tools')->json('data'), 'name');

    ($this->resolveKeyTo)($user, $this->identityOf($user, ['facture.lire']));
    $with = Arr::pluck($this->signIn($user)->getJson('/api/tools')->json('data'), 'name');

    expect($without)->not->toContain('get_invoices')
        ->and($with)->toContain('get_invoices');
});

it('leaves out the database tools while the SQL gateway is not configured', function () {
    $user = $this->mcpUser(['can_sql' => true]);
    $rights = ['facture.lire', 'societe.client.voir'];
    ($this->resolveKeyTo)($user, $this->identityOf($user, $rights));

    $configured = Arr::pluck($this->signIn($user)->getJson('/api/tools')->json('data'), 'name');

    $this->sql->configured = false;
    $names = Arr::pluck($this->signIn($user)->getJson('/api/tools')->json('data'), 'name');

    expect($configured)->toContain('get_sales_summary')
        ->and($names)->not->toContain('get_sales_summary')
        ->and($names)->toBe(($this->listedByServer)($user, $rights));
});

it('lists the tools of the version of the instance', function () {
    $user = $this->mcpUser();
    $version = new DolibarrVersion('20.0.4');
    $this->app->instance(VersionResolver::class, new FakeVersionResolver($version));
    ($this->resolveKeyTo)($user, $this->identityOf($user));

    $names = Arr::pluck($this->signIn($user)->getJson('/api/tools')->json('data'), 'name');

    expect($names)->not->toContain('get_vat_rates')
        ->and($names)->toBe(($this->listedByServer)($user, [], $version));
});

it('does not leave an MCP context behind', function () {
    $user = $this->mcpUser();
    ($this->resolveKeyTo)($user, $this->identityOf($user));

    $this->signIn($user)->getJson('/api/tools')->assertOk();

    expect(McpContext::current())->toBeNull();
});

it('refuses a user without the use permission, as /mcp does', function () {
    $this->forbidResolve();

    $this->signIn($this->mcpUser(['can_use' => false]))
        ->getJson('/api/tools')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});

it('answers 401 to an anonymous visitor', function () {
    $this->getJson('/api/tools')->assertUnauthorized();
});

it('ends the session of a user whose key is no longer stored', function () {
    $this->forbidResolve();
    $user = $this->mcpUser(['api_key' => null]);

    $this->signIn($user)->getJson('/api/tools')->assertUnauthorized()->assertJsonStructure(['message']);

    $this->assertGuest('web');
});

it('ends the session when Dolibarr refuses the stored key', function (Throwable $failure) {
    $user = $this->mcpUser();
    ($this->resolveKeyTo)($user, $failure);

    $this->signIn($user)->getJson('/api/tools')->assertUnauthorized()->assertJsonStructure(['message']);

    $this->assertGuest('web');
})->with([
    'rejected' => fn() => new InvalidApiKeyException('Rejected', 401),
    'owner not disclosed' => fn() => new IdentityForbiddenException('Forbidden', 403),
]);

it('ends the session when the stored key belongs to another Dolibarr user', function () {
    $user = $this->mcpUser();
    ($this->resolveKeyTo)($user, new DolibarrIdentity($user->dolibarr_id + 1, 'someone', null, null, false, ['facture.lire']));

    $this->signIn($user)->getJson('/api/tools')->assertUnauthorized();

    $this->assertGuest('web');
});

it('answers 502 and keeps the session while Dolibarr cannot be reached', function () {
    $user = $this->mcpUser();
    ($this->resolveKeyTo)($user, new DolibarrApiException('Connection refused', 0));

    $this->signIn($user)
        ->getJson('/api/tools')
        ->assertStatus(502)
        ->assertJsonPath('message', 'Dolibarr cannot be reached.');

    $this->assertAuthenticatedAs($user, 'web');
});
