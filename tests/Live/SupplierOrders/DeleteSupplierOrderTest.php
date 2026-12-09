<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\SupplierOrders\DeleteSupplierOrder;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(fn() => $this->supplier = $this->seedThirdParty());
});

afterEach(function () {
    $this->deleteSeeds();
});

it('deletes a supplier order whatever its status and tells which one it was', function (?int $status) {
    $order = $this->seedSupplierOrder($this->supplier, [
        'ref_supplier' => 'MCP-LIVE-DELETE',
        'lines' => [['desc' => 'MCP live test line', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_type' => 1]],
    ], $status);

    $result = $this->callTool(DeleteSupplierOrder::class, ['order_id' => $order])->assertOk()->json();

    expect($result['deleted'])->toMatchArray([
        'id' => (string) $order,
        'socid' => (string) $this->supplier,
        'ref_supplier' => 'MCP-LIVE-DELETE',
        'status' => (string) ($status ?? 0),
    ])
        ->and(fn() => $this->raw->get("supplierorders/{$order}"))->toThrow(DolibarrApiException::class);
})->with(['draft' => null, 'approved' => 2, 'received' => 5, 'cancelled' => 6]);

it('reports a supplier order that does not exist, deleting nothing', function () {
    $this->callTool(DeleteSupplierOrder::class, ['order_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    $this->assertRefusedLocally(DeleteSupplierOrder::class, ['order_id' => $id], 'order id');
})->with([0, -1, 'PO-1', '1,2']);
