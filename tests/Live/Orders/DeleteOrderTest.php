<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Orders\DeleteOrder;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->customer = $this->seedThirdParty();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('deletes an order whatever its status and tells which one it was', function (?int $status) {
    $order = $this->seedOrder($this->customer, ['ref_client' => 'PO-DELETE'], [['product_type' => 1, 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'desc' => 'MCP live test line']], $status);

    $result = $this->callTool(DeleteOrder::class, ['order_id' => $order])->assertOk()->json();

    expect($result['deleted'])->toMatchArray([
        'id' => (string) $order,
        'socid' => (string) $this->customer,
        'ref_client' => 'PO-DELETE',
        'status' => (string) ($status ?? 0),
    ])
        ->and(fn() => $this->raw->get("orders/{$order}"))->toThrow(DolibarrApiException::class);
})->with(['draft' => null, 'validated' => 1, 'closed' => 3, 'cancelled' => -1]);

it('reports an order that does not exist, deleting nothing', function () {
    $this->callTool(DeleteOrder::class, ['order_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    $this->assertRefusedLocally(DeleteOrder::class, ['order_id' => $id], 'order id');
})->with([0, -1, 'CO2412-0001', '1,2']);
