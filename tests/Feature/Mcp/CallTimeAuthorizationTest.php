<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Analytics\GetSalesSummary;
use App\Mcp\Tools\Customers\CreateCustomer;
use App\Mcp\Tools\Customers\GetCustomers;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(fn() => $this->fakeDolibarr());

it('refuses through the server a tool hidden by the MCP permissions', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => false]), ['societe.creer']);

    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme'])
        ->assertNotRegistered()
        ->assertErrorCode(-32602);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses through the server a tool hidden by the Dolibarr rights', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.lire']);

    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme'])->assertNotRegistered();

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses through the server a database tool while the gateway is not configured', function () {
    $this->sql->configured = false;
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), ['facture.lire']);

    DolibarrServer::tool(GetSalesSummary::class)->assertNotRegistered();

    expect($this->sql->queries)->toBe([]);
});

it('refuses in the tool itself a call the user may not make', function (string $tool, array $permissions, array $rights, array $arguments) {
    $this->actAsMcpUser($this->mcpUser($permissions), $rights);

    $response = app($tool)->handle(new Request($arguments));

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('is not available to the current user')
        ->and($this->dolibarr->calls)->toBe([])
        ->and($this->sql->queries)->toBe([]);
})->with([
    'write without permission' => [CreateCustomer::class, ['can_write' => false], ['societe.creer'], ['name' => 'Acme']],
    'write without right' => [CreateCustomer::class, ['can_write' => true], [], ['name' => 'Acme']],
    'read without use permission' => [GetCustomers::class, ['can_use' => false], ['societe.lire'], []],
    'database without permission' => [GetSalesSummary::class, ['can_sql' => false], ['facture.lire'], []],
]);

it('refuses in every tool itself a call outside an authenticated request', function (string $tool) {
    $response = app($tool)->handle(new Request());

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('is not available to the current user')
        ->and($this->dolibarr->calls)->toBe([])
        ->and($this->sql->queries)->toBe([]);
})->with(fn(): array => DolibarrServer::toolClasses());

it('refuses in every tool itself a call from a user without the use permission', function (string $tool) {
    $user = $this->mcpUser(['can_use' => false, 'can_write' => true, 'can_delete' => true, 'can_sql' => true, 'can_accounting' => true]);
    $this->actAsMcpUser($user);
    $this->actAsMcpUser($user, [...app($tool)->requiredRights(), 'societe.client.voir']);

    $response = app($tool)->handle(new Request());

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('is not available to the current user')
        ->and($this->dolibarr->calls)->toBe([])
        ->and($this->sql->queries)->toBe([]);
})->with(fn(): array => DolibarrServer::toolClasses());
