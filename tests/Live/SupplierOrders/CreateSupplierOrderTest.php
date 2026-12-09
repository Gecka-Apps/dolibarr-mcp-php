<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Mcp\Tools\SupplierOrders\CreateSupplierOrder;
use Carbon\CarbonImmutable;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(fn() => $this->supplier = $this->seedThirdParty());

    // Create a supplier order through the tool, remember it for deletion
    // and return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateSupplierOrder::class, $arguments)->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->track('supplierorders', $result['id']);

        return $this->raw->get("supplierorders/{$result['id']}");
    };
});

afterEach(function () {
    $this->deleteSeeds();
});

it('creates a draft supplier order with its header and lines, a product line typed by its product', function () {
    $product = $this->catalogueProduct();
    $zone = app(DolibarrDates::class)->timezone;

    $stored = ($this->create)([
        'socid' => $this->supplier,
        'ref_supplier' => 'MCP-LIVE-QUOTE',
        'delivery_date' => '2026-12-24',
        'note_public' => 'MCP live test public',
        'note_private' => 'MCP live test private',
        'lines' => [
            ['product_id' => $product['id'], 'qty' => 3, 'subprice' => 1200, 'tva_tx' => 11, 'ref_supplier' => 'SKU-9'],
            ['desc' => 'MCP live test transport', 'qty' => 1, 'subprice' => 5000, 'tva_tx' => 0, 'product_type' => 1, 'remise_percent' => 10],
        ],
    ]);

    // Dolibarr 24 numbers inline lines out of order, so they are found by
    // their product.
    $lines = collect($stored['lines']);

    expect($stored)->toMatchArray([
        'socid' => (string) $this->supplier,
        'status' => '0',
        'ref_supplier' => 'MCP-LIVE-QUOTE',
        'note_public' => 'MCP live test public',
        'note_private' => 'MCP live test private',
    ])
        ->and((int) $stored['delivery_date'])->toBe(CarbonImmutable::parse('2026-12-24', $zone)->getTimestamp())
        ->and($stored['lines'])->toHaveCount(2)
        ->and($lines->firstWhere('fk_product', '!==', null))->toMatchArray(['fk_product' => (string) $product['id'], 'product_type' => (string) $product['type'], 'qty' => '3', 'ref_supplier' => 'SKU-9'])
        ->and($lines->firstWhere('fk_product', null))->toMatchArray(['desc' => 'MCP live test transport', 'fk_product' => null, 'product_type' => '1', 'remise_percent' => '10'])
        ->and((float) $stored['total_ht'])->toBe(3600.0 + 4500.0)
        ->and((float) $stored['total_tva'])->toBe(396.0);
});

it('creates a product line without a description', function () {
    $product = $this->catalogueProduct();

    $stored = ($this->create)(['socid' => $this->supplier, 'lines' => [
        ['product_id' => $product['id'], 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0],
    ]]);

    expect($stored['lines'][0])->toMatchArray(['fk_product' => (string) $product['id'], 'product_type' => (string) $product['type']]);
});

it('creates a supplier order without lines', function () {
    $stored = ($this->create)(['socid' => $this->supplier]);

    expect($stored)->toMatchArray(['socid' => (string) $this->supplier, 'status' => '0', 'lines' => []]);
});

it('creates the order of a restricted user after checking the supplier', function () {
    $this->actAsRestrictedUser();

    ($this->create)(['socid' => $this->supplier]);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['thirdparties/' . $this->supplier, 'supplierorders']);
});

it('refuses for a restricted user a supplier that does not exist, without creating anything', function () {
    $this->actAsRestrictedUser();

    $this->callTool(CreateSupplierOrder::class, ['socid' => 999999999])
        ->assertHasErrors(['Third party 999999999 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

// Dolibarr does not check the product of a supplier order line; reading it
// for its type refuses one that does not exist.
it('refuses a line of a product that does not exist, creating nothing', function () {
    $before = $this->raw->list('supplierorders', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']);

    $this->callTool(CreateSupplierOrder::class, ['socid' => $this->supplier, 'lines' => [
        ['product_id' => 999999999, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0],
    ]])->assertHasErrors(['Product 999999999 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['products/999999999'])
        ->and($this->raw->list('supplierorders', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']))->toBe($before);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateSupplierOrder::class, ['socid' => 1, ...$arguments], $message);
})->with([
    'no supplier' => [['socid' => null], 'socid'],
    'supplier as a name' => [['socid' => 'OPT'], 'socid'],
    'supplier_id instead of socid' => [['supplier_id' => 1], 'Unknown argument(s): supplier_id.'],
    'order date' => [['date' => '2026-12-02'], 'Unknown argument(s): date.'],
    'delivery date in another format' => [['delivery_date' => '24/12/2026'], 'delivery date'],
    'reference too long' => [['ref_supplier' => str_repeat('x', 256)], 'ref supplier'],
    'lines as an object' => [['lines' => ['desc' => 'x', 'qty' => 1]], 'lines'],
    'unknown line field' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0, 'total_ht' => 1]]], 'lines.0'],
    'free line without type' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0]]], 'lines.0: A free line needs its type'],
    'product line with a type' => [['lines' => [['product_id' => 1, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0]]], 'lines.0: product_type is taken from the product'],
    'line without price' => [['lines' => [['desc' => 'x', 'qty' => 1, 'tva_tx' => 0, 'product_type' => 0]]], 'lines.0'],
    'line type outside the list' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 2]]], 'lines.0.product_type'],
    'line VAT above 100' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 150, 'product_type' => 0]]], 'lines.0.tva_tx'],
    'line reference too long' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0, 'ref_supplier' => str_repeat('x', 129)]]], 'lines.0.ref_supplier'],
    'free line without description' => [['lines' => [['qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0]]], 'lines.0: A free line needs a description'],
    'too many lines' => [['lines' => array_fill(0, 101, ['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0])], 'lines'],
]);
