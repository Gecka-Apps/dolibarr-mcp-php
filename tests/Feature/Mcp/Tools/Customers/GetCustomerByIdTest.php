<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\GetCustomerById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['societe.lire']);
});

it('returns every field of the third party with formatted dates', function () {
    $fixture = $this->dolibarrFixture('customer/detail');
    $this->dolibarr->respond('GET', 'thirdparties/162', $fixture);

    $customer = DolibarrServer::tool(GetCustomerById::class, ['customer_id' => 162])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'thirdparties/162', 'data' => []]])
        ->and(array_keys($customer))->toBe(array_values(array_diff(array_keys($fixture), ['webservices_key'])))
        ->and($customer['name'])->toBe($fixture['name'])
        ->and($customer['date_creation'])->toBe('2026-02-11T17:00:19+11:00')
        ->and($customer['date_modification'])->toBeNull();
});

it('leaves the web service key out unless it is requested', function () {
    $this->dolibarr->respond('GET', 'thirdparties/162', [...$this->dolibarrFixture('customer/detail'), 'webservices_key' => 'k3y']);

    DolibarrServer::tool(GetCustomerById::class, ['customer_id' => 162])->assertDontSee('k3y');

    DolibarrServer::tool(GetCustomerById::class, ['customer_id' => 162, 'fields' => 'id,webservices_key'])
        ->assertSee('{"id":"162","webservices_key":"k3y"}');
});

it('names the hidden field in the description of fields', function () {
    $schema = DolibarrServer::tools()->definition('get_customer_by_id')['inputSchema'];

    expect($schema['required'])->toBe(['customer_id'])
        ->and($schema['properties']['fields']['description'])->toContain('webservices_key');
});

it('refuses the requested fields the third party does not carry', function () {
    $this->dolibarr->respond('GET', 'thirdparties/162', $this->dolibarrFixture('customer/detail'));

    DolibarrServer::tool(GetCustomerById::class, ['customer_id' => 162, 'fields' => 'id,nom,siren'])
        ->assertHasErrors(['Unknown field(s): nom, siren.']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(GetCustomerById::class, ['customer_id' => $id])->assertHasErrors(['customer id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -3, 'ACME', 1.5]);

it('reports a third party Dolibarr does not find or does not let the user see', function (int $status, string $message) {
    $this->dolibarr->respond('GET', 'thirdparties/9999', new DolibarrApiException($message, $status));

    DolibarrServer::tool(GetCustomerById::class, ['customer_id' => 9999])
        ->assertHasErrors(["Dolibarr refused the request (HTTP {$status}): {$message}"]);
})->with([
    'unknown' => [404, 'Not Found: Thirdparty not found'],
    'not one of the user\'s third parties' => [403, 'Forbidden: Access not allowed for login jdoe on this thirdparty'],
]);
