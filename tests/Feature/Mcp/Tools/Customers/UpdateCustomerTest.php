<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\UpdateCustomer;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.creer']);
    $this->dolibarr->respond('PUT', 'thirdparties/162', $this->dolibarrFixture('customer/detail'));
});

it('publishes the arguments it takes, the identifier required', function () {
    $schema = DolibarrServer::tools()->definition('update_customer')['inputSchema'];

    expect($schema['required'])->toBe(['customer_id'])
        ->and(array_keys($schema['properties']))->toBe([
            'customer_id', 'name', 'email', 'phone', 'address', 'town', 'zip', 'name_alias', 'idprof1',
            'tva_intra', 'country_id', 'status', 'client', 'fournisseur',
        ]);
});

it('sends only the given fields and returns the stored third party in the standard shape', function () {
    $customer = DolibarrServer::tool(UpdateCustomer::class, ['customer_id' => 162, 'email' => 'billing@acme.test', 'status' => 0])
        ->assertOk()
        ->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'PUT',
        'path' => 'thirdparties/162',
        'data' => ['email' => 'billing@acme.test', 'status' => 0],
    ]])
        ->and(array_keys($customer))->each->toBeIn(EntityDefinition::of('customer')->standard())
        ->and($customer['id'])->toBe('162');
});

it('changes one flag without touching the other', function (array $arguments, array $expected) {
    $this->dolibarr->respond('GET', 'thirdparties/162', ['id' => '162', 'code_client' => 'CU2411-0001', 'code_fournisseur' => 'SU2411-0001']);

    DolibarrServer::tool(UpdateCustomer::class, ['customer_id' => 162, ...$arguments])->assertOk();

    expect(end($this->dolibarr->calls)['data'])->toBe($expected);
})->with([
    'customer off' => [['client' => 0], ['client' => 0]],
    'prospect' => [['client' => 2], ['client' => 2]],
    'supplier' => [['fournisseur' => 1], ['fournisseur' => 1]],
    'supplier off' => [['fournisseur' => 0], ['fournisseur' => 0]],
]);

it('asks Dolibarr for the code a new customer or supplier lacks', function (array $arguments, array $codes, array $expected) {
    $this->dolibarr->respond('GET', 'thirdparties/162', ['id' => '162', ...$codes]);

    DolibarrServer::tool(UpdateCustomer::class, ['customer_id' => 162, ...$arguments])->assertOk();

    expect($this->dolibarr->calls[0])->toBe(['method' => 'GET', 'path' => 'thirdparties/162', 'data' => []])
        ->and($this->dolibarr->calls[1]['data'])->toBe($expected);
})->with([
    'customer without code' => [['client' => 1], ['code_client' => null], ['client' => 1, 'code_client' => '-1']],
    'prospect with an empty code' => [['client' => 3], ['code_client' => ''], ['client' => 3, 'code_client' => '-1']],
    'supplier without code' => [['fournisseur' => 1], ['code_fournisseur' => null], ['fournisseur' => 1, 'code_fournisseur' => '-1']],
    'both, the customer coded' => [['client' => 1, 'fournisseur' => 1], ['code_client' => 'CU1', 'code_fournisseur' => null], ['client' => 1, 'fournisseur' => 1, 'code_fournisseur' => '-1']],
]);

it('reads nothing first when no flag is turned on', function () {
    DolibarrServer::tool(UpdateCustomer::class, ['customer_id' => 162, 'client' => 0, 'name' => 'Acme'])->assertOk();

    expect($this->dolibarr->calls)->toHaveCount(1)
        ->and($this->dolibarr->calls[0]['method'])->toBe('PUT');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateCustomer::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no identifier' => [['name' => 'Acme'], 'customer id'],
    'nothing to change' => [['customer_id' => 162], 'Nothing to change: give at least one of name, email, phone, address, town, zip, name_alias, idprof1, tva_intra, country_id, status, client, fournisseur.'],
    'blank name' => [['customer_id' => 162, 'name' => '   '], 'The name cannot be blank.'],
    'empty email' => [['customer_id' => 162, 'email' => ''], 'email'],
    'invalid email' => [['customer_id' => 162, 'email' => 'nope'], 'email'],
    'zip longer than its column' => [['customer_id' => 162, 'zip' => str_repeat('9', 26)], 'zip'],
    'client outside the list' => [['customer_id' => 162, 'client' => 4], 'The client argument must be one of: 0, 1, 2, 3.'],
    'fournisseur outside the list' => [['customer_id' => 162, 'fournisseur' => 2], 'The fournisseur argument must be one of: 0, 1.'],
    'status outside the list' => [['customer_id' => 162, 'status' => -1], 'The status argument must be one of: 0, 1.'],
    'type of the creation tool' => [['customer_id' => 162, 'type' => 2], 'Unknown argument(s): type.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('PUT', 'thirdparties/162', new DolibarrApiException('Forbidden: Access not allowed for login jdoe', 403));

    DolibarrServer::tool(UpdateCustomer::class, ['customer_id' => 162, 'name' => 'Acme'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Access not allowed for login jdoe']);
});
