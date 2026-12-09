<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\SupplierOrders\GetSupplierOrders;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

/** Supplier order status codes each value of the status filter matches. */
const LIVE_GET_SUPPLIER_ORDERS_STATUSES = [
    'draft' => [0], 'validated' => [1], 'approved' => [2], 'running' => [3],
    'received_start' => [4], 'received_end' => [5], 'cancelled' => [6, 7], 'refused' => [9],
];

/** Sortable supplier order fields holding text. */
const LIVE_GET_SUPPLIER_ORDERS_TEXT_FIELDS = ['ref', 'ref_supplier'];

beforeEach(function () {
    $this->connectToLiveDolibarr();

    // One supplier order of a new supplier in every status Dolibarr knows,
    // the first ones with lines and different amounts.
    $this->seeding(function () {
        $this->supplier = $this->seedThirdParty();
        $this->orders = [];

        foreach ([0, 1, 2, 3, 4, 5, 6, 7, 9] as $i => $status) {
            $this->orders[$status] = $this->seedSupplierOrder($this->supplier, [
                'ref_supplier' => 'MCP-LIVE-' . (9 - $i),
                'delivery_date' => time() + 86400 * $i,
                'lines' => $i < 3 ? [['desc' => 'MCP live test line', 'qty' => $i + 1, 'subprice' => 100 * (3 - $i), 'tva_tx' => 0, 'product_type' => 1, 'date_start' => time()]] : [],
            ], $status === 0 ? null : $status);
        }
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

it('returns a page of supplier orders in the summary shape, with formatted dates', function () {
    $page = $this->callTool(GetSupplierOrders::class, ['sortfield' => 'id', 'sortorder' => 'DESC'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThanOrEqual(9)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $order) {
        expect(array_diff(array_keys($order), EntityDefinition::of('supplier_order')->summary()))->toBe([]);
        $this->assertNoRawTimestamps($order, 'supplier order');
    }
});

it('filters on every status', function (string $status) {
    $page = $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'status' => $status, 'fields' => 'id,status'])->assertOk()->json();
    $codes = LIVE_GET_SUPPLIER_ORDERS_STATUSES[$status];

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toEqualCanonicalizing(array_values(array_intersect_key($this->orders, array_flip($codes))))
        ->and(array_map(intval(...), array_column($page['items'], 'status')))->each->toBeIn($codes);
})->with(array_keys(LIVE_GET_SUPPLIER_ORDERS_STATUSES));

it('filters on the supplier', function () {
    $other = $this->seedSupplierOrder($this->seedThirdParty());

    $page = $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toEqualCanonicalizing(array_values($this->orders))
        ->and(array_map(intval(...), array_column($page['items'], 'id')))->not->toContain($other);
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'sortfield' => $field, 'sortorder' => $order, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_SUPPLIER_ORDERS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('supplier_order')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBe(9);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "supplier orders by {$field}");
})->with(fn(): array => EntityDefinition::of('supplier_order')->sortFields())->with(['ASC', 'DESC']);

it('pages through the orders of a supplier', function () {
    $ids = [];

    foreach ([1, 2, 3, 4] as $page) {
        $result = $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'limit' => 3, 'page' => $page, 'sortfield' => 'id', 'fields' => 'id'])->assertOk()->json();
        $ids = [...$ids, ...array_map(intval(...), array_column($result['items'], 'id'))];
    }

    expect($ids)->toBe(array_values(collect($this->orders)->sort()->all()));
});

it('returns the lines reduced to the line fields when asked for them', function () {
    $page = $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'status' => 'draft', 'fields' => 'id,lines'])->assertOk()->json();
    $line = $page['items'][0]['lines'][0];

    expect(array_diff(array_keys($line), EntityDefinition::of('supplier_order')->lineFields()))->toBe([])
        ->and($line['date_start'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');
});

it('returns an empty page for a supplier without orders and past the last page', function () {
    $empty = $this->seedThirdParty();

    $this->callTool(GetSupplierOrders::class, ['socid' => $empty])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
    $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'page' => 99999])->assertOk()->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('refuses the fields Dolibarr does not return, naming them', function () {
    $this->callTool(GetSupplierOrders::class, ['socid' => $this->supplier, 'fields' => 'id,supplier_name'])
        ->assertHasErrors(['Unknown field(s): supplier_name.']);
});

it('is offered to a user restricted to their own third parties from 24.0.4 only', function () {
    $this->actAsRestrictedUser();

    if (app(DolibarrVersion::class)->atLeast('24.0.4')) {
        expect(DolibarrServer::tools()->names())->toContain('get_supplier_orders');

        return;
    }

    $this->callTool(GetSupplierOrders::class)->assertNotRegistered();

    expect($this->dolibarr->calls)->toBe([])
        ->and(DolibarrServer::tools()->names())->not->toContain('get_supplier_orders');
});

it('refuses a status the tool does not know', function (mixed $status) {
    $this->assertRefusedLocally(GetSupplierOrders::class, ['status' => $status], 'The status argument must be one of: draft, validated, approved, running, received_start, received_end, cancelled, refused.');
})->with([1, '1', 'Draft', 'received', 'canceled']);

it('refuses what Dolibarr cannot sort by, listing the accepted fields', function (string $sortfield) {
    $this->assertRefusedLocally(GetSupplierOrders::class, ['sortfield' => $sortfield], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('supplier_order')->sortFields()) . '.');
})->with(['computed date' => 'date', 'SQL column' => 't.date_livraison', 'unknown field' => 'bogus']);

it('refuses invalid paging and filtering arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetSupplierOrders::class, $arguments, $message);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'huge limit' => [['limit' => 101], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'supplier 0' => [['socid' => 0], 'socid'],
    'supplier list' => [['socid' => '1,2'], 'socid'],
    'product filter' => [['product_ids' => '1'], 'Unknown argument(s): product_ids.'],
    'raw filter' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
