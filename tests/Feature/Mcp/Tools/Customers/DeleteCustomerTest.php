<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\DeleteCustomer;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['societe.supprimer']);
    $this->dolibarr->respond('GET', 'thirdparties/162', $this->dolibarrFixture('customer/detail'));
});

it('deletes the third party and tells which one it was', function () {
    $this->dolibarr->respond('DELETE', 'thirdparties/162', ['success' => ['code' => 200, 'message' => 'Object deleted']]);

    DolibarrServer::tool(DeleteCustomer::class, ['customer_id' => 162])
        ->assertOk()
        ->assertSee('{"deleted":{"id":"162","name":"Name 1"}}');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'thirdparties/162', 'data' => []],
        ['method' => 'DELETE', 'path' => 'thirdparties/162', 'data' => []],
    ]);
});

it('reports a third party Dolibarr keeps', function () {
    $this->dolibarr->respond('DELETE', 'thirdparties/162', new DolibarrApiException("Conflict: Can't delete, that product is probably used", 409));

    DolibarrServer::tool(DeleteCustomer::class, ['customer_id' => 162])
        ->assertHasErrors(["Dolibarr refused the request (HTTP 409): Conflict: Can't delete, that product is probably used"]);
});

it('deletes nothing when the third party cannot be read', function () {
    $this->dolibarr->respond('GET', 'thirdparties/162', new DolibarrApiException('Not Found: Thirdparty not found', 404));

    DolibarrServer::tool(DeleteCustomer::class, ['customer_id' => 162])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Thirdparty not found']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an identifier that is not a positive integer', function (array $arguments, string $message) {
    DolibarrServer::tool(DeleteCustomer::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'customer id'],
    'zero' => [['customer_id' => 0], 'customer id'],
    'name' => [['customer_id' => 'Acme'], 'customer id'],
    'unknown argument' => [['customer_id' => 1, 'force' => true], 'Unknown argument(s): force.'],
]);
