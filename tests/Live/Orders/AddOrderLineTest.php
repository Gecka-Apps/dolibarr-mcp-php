<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Orders\AddOrderLine;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(fn() => $this->order = $this->seedOrder($this->seedThirdParty()));
});

afterEach(function () {
    $this->deleteSeeds();
});

it('adds a free line, Dolibarr computing the totals', function (int $type) {
    $result = $this->callTool(AddOrderLine::class, [
        'order_id' => $this->order, 'desc' => 'MCP live test line', 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 11, 'remise_percent' => 10, 'product_type' => $type,
    ])->assertOk()->json();

    $stored = $this->raw->get("orders/{$this->order}");
    $line = $stored['lines'][0];

    expect($result)->toBe(['order_id' => $this->order, 'line_id' => (int) $line['id']])
        ->and($line)->toMatchArray(['desc' => 'MCP live test line', 'product_type' => (string) $type, 'fk_product' => null, 'qty' => '2', 'remise_percent' => '10'])
        ->and((float) $line['subprice'])->toBe(1000.0)
        ->and((float) $line['tva_tx'])->toBe(11.0)
        ->and((float) $line['total_ht'])->toBe(1800.0)
        ->and((float) $stored['total_ttc'])->toBe(1998.0);
})->with(['product' => 0, 'service' => 1]);

it('adds a catalogue product, which brings its own type', function (int $type) {
    $product = $this->catalogueProduct($type);

    $this->callTool(AddOrderLine::class, ['order_id' => $this->order, 'product_id' => $product['id'], 'qty' => 1, 'subprice' => 50, 'tva_tx' => 0])->assertOk();

    $line = $this->raw->get("orders/{$this->order}")['lines'][0];

    expect($line['fk_product'])->toBe((string) $product['id'])
        ->and($line['product_type'])->toBe((string) $product['type']);
})->with(['product' => 0, 'service' => 1]);

it('refuses a line on an order that is not a draft, adding nothing', function (int $status) {
    $this->raw->put("orders/{$this->order}", ['status' => $status]);

    $this->callTool(AddOrderLine::class, ['order_id' => $this->order, 'desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 1])
        ->assertHasErrors(["is not a draft (status {$status})"]);

    expect($this->raw->get("orders/{$this->order}")['lines'])->toBe([]);
})->with([1, 3, -1]);

it('reports an order that does not exist', function () {
    $this->callTool(AddOrderLine::class, ['order_id' => 999999999, 'desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('reports a product that does not exist, adding nothing', function () {
    $this->callTool(AddOrderLine::class, ['order_id' => $this->order, 'product_id' => 999999999, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0])
        ->assertHasErrors(['Dolibarr refused the request']);

    expect($this->raw->get("orders/{$this->order}")['lines'])->toBe([]);
});

it('refuses an incomplete, contradictory or invalid line before writing', function (array $arguments, string $message) {
    $this->callTool(AddOrderLine::class, ['order_id' => $this->order, 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'free line without description' => [['product_type' => 1], 'A free line needs a description'],
    'free line without type' => [['desc' => 'x'], 'A free line needs its type'],
    'product with a type' => [['product_id' => 1, 'product_type' => 1], 'product_type is taken from the product'],
    'type outside the list' => [['desc' => 'x', 'product_type' => 2], 'The product_type argument must be one of: 0, 1.'],
    'type as text' => [['desc' => 'x', 'product_type' => 'service'], 'product_type'],
    'negative VAT' => [['desc' => 'x', 'product_type' => 0, 'tva_tx' => -1], 'tva tx'],
    'VAT above 100' => [['desc' => 'x', 'product_type' => 0, 'tva_tx' => 101], 'tva tx'],
    'discount above 100' => [['desc' => 'x', 'product_type' => 0, 'remise_percent' => 100.5], 'remise percent'],
    'quantity as text' => [['desc' => 'x', 'product_type' => 0, 'qty' => 'one'], 'qty'],
    'price as text' => [['desc' => 'x', 'product_type' => 0, 'subprice' => '12,50'], 'subprice'],
    'product 0' => [['product_id' => 0], 'product id'],
    'empty description' => [['desc' => '', 'product_type' => 0], 'desc'],
    'total' => [['desc' => 'x', 'product_type' => 0, 'total_ht' => 100], 'Unknown argument(s): total_ht.'],
]);

it('requires the quantity, the unit price, the VAT rate and the order', function (string $missing) {
    $arguments = ['order_id' => $this->order, 'desc' => 'x', 'product_type' => 0, 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11];
    unset($arguments[$missing]);

    $this->assertRefusedLocally(AddOrderLine::class, $arguments, str_replace('_', ' ', $missing));
})->with(['qty', 'subprice', 'tva_tx', 'order_id']);
