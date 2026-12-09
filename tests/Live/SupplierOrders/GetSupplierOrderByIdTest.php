<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\SupplierOrders\GetSupplierOrderById;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->order = $this->seedSupplierOrder($this->seedThirdParty(), [
            'ref_supplier' => 'MCP-LIVE-DETAIL',
            'note_private' => 'Private',
            'delivery_date' => time() + 86400 * 7,
            'lines' => [
                ['desc' => 'Dated service', 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 0, 'product_type' => 1, 'date_start' => time(), 'date_end' => time() + 86400 * 30],
                ['desc' => 'Free product', 'qty' => 3, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 0, 'ref_supplier' => 'SKU-1', 'ref_fourn' => 'SKU-1'],
            ],
        ]);
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

it('returns the whole supplier order with formatted dates and reduced lines', function () {
    $order = $this->callTool(GetSupplierOrderById::class, ['order_id' => $this->order])->assertOk()->json();

    expect($order)->toMatchArray(['id' => (string) $this->order, 'ref_supplier' => 'MCP-LIVE-DETAIL', 'note_private' => 'Private', 'status' => '0'])
        ->and($order['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($order['delivery_date'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and($order['lines'])->toHaveCount(2)
        ->and(collect($order['lines'])->firstWhere('description', 'Free product')['ref_supplier'])->toBe('SKU-1');

    foreach ($order['lines'] as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('supplier_order')->lineFields()))->toBe([]);
    }

    $this->assertNoRawTimestamps($order, 'supplier order');
});

it('returns only the named fields', function () {
    $order = $this->callTool(GetSupplierOrderById::class, ['order_id' => $this->order, 'fields' => 'id,ref_supplier,total_ht'])->assertOk()->json();

    expect(array_keys($order))->toEqualCanonicalizing(['id', 'ref_supplier', 'total_ht'])
        ->and((float) $order['total_ht'])->toBe(9300.0);
});

it('refuses a field the supplier order does not have', function () {
    $this->callTool(GetSupplierOrderById::class, ['order_id' => $this->order, 'fields' => 'id,online_payment_url'])
        ->assertHasErrors(['Unknown field(s): online_payment_url.']);
});

it('reports a supplier order that does not exist', function () {
    $this->callTool(GetSupplierOrderById::class, ['order_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    $this->assertRefusedLocally(GetSupplierOrderById::class, ['order_id' => $id], 'order id');
})->with([0, -1, 'PO-1', 2.5]);
