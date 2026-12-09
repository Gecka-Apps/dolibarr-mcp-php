<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Orders\UpdateOrderLine;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

/** Line fields that an update of other fields must leave as they were. */
const LIVE_UPDATE_ORDER_LINE_KEPT = [
    'desc', 'label', 'product_type', 'fk_product', 'qty', 'subprice', 'remise_percent', 'tva_tx',
    'vat_src_code', 'localtax1_tx', 'localtax2_tx', 'info_bits', 'special_code', 'fk_parent_line',
    'fk_fournprice', 'pa_ht', 'fk_unit', 'ref_ext', 'rang', 'date_start', 'date_end',
    'multicurrency_subprice', 'array_options',
];

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->customer = $this->seedThirdParty();
        $this->product = $this->catalogueProduct();
        $this->order = $this->seedOrder($this->customer, [], [
            [
                'product_type' => 1, 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 11, 'remise_percent' => 10, 'pa_ht' => 400,
                'desc' => 'MCP live test dated service', 'date_start' => time() - 86400, 'date_end' => time() + 86400 * 30,
            ],
            ['fk_product' => $this->product['id'], 'qty' => 1, 'subprice' => 50, 'tva_tx' => 0, 'desc' => 'MCP live test product'],
        ]);
    });

    $lines = $this->raw->get("orders/{$this->order}")['lines'];
    $this->service = $lines[0];
    $this->productLine = $lines[1];

    // A line of the order as Dolibarr stores it now.
    $this->line = fn(string $id): array => collect($this->raw->get("orders/{$this->order}")['lines'])->firstWhere('id', $id);
});

afterEach(function () {
    $this->deleteSeeds();
});

it('changes the quantity and keeps every other field of the line', function () {
    $result = $this->callTool(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->service['id'], 'qty' => 5])->assertOk()->json();

    $after = ($this->line)($this->service['id']);

    expect($after['qty'])->toBe('5')
        ->and((float) $after['total_ht'])->toBe(4500.0)
        ->and($result['id'])->toBe((string) $this->order)
        ->and((float) $result['total_ht'])->toBe(4550.0);

    foreach (array_diff(LIVE_UPDATE_ORDER_LINE_KEPT, ['qty']) as $field) {
        expect($after[$field])->toEqual($this->service[$field], "{$field} changed.");
    }

    $this->assertNoRawTimestamps($result, 'order');
});

it('changes the description, the price, the VAT rate and the discount together', function () {
    $this->callTool(UpdateOrderLine::class, [
        'order_id' => $this->order, 'line_id' => (int) $this->service['id'],
        'desc' => 'Renamed service', 'subprice' => 1200, 'tva_tx' => 22, 'remise_percent' => 0,
    ])->assertOk();

    $after = ($this->line)($this->service['id']);

    expect($after['desc'])->toBe('Renamed service')
        ->and((float) $after['subprice'])->toBe(1200.0)
        ->and((float) $after['multicurrency_subprice'])->toBe(1200.0)
        ->and((float) $after['tva_tx'])->toBe(22.0)
        ->and((float) $after['remise_percent'])->toBe(0.0)
        ->and((float) $after['total_ht'])->toBe(2400.0)
        ->and((float) $after['total_ttc'])->toBe(2928.0);

    foreach (['date_start', 'date_end', 'pa_ht', 'product_type', 'rang', 'qty'] as $field) {
        expect($after[$field])->toEqual($this->service[$field], "{$field} changed.");
    }
});

it('changes the type of a free line', function () {
    $this->callTool(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->service['id'], 'product_type' => 0])->assertOk();

    expect(($this->line)($this->service['id'])['product_type'])->toBe('0');
});

it('keeps the product of a catalogue line', function () {
    $this->callTool(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->productLine['id'], 'qty' => 4])->assertOk();

    $after = ($this->line)($this->productLine['id']);

    expect($after['qty'])->toBe('4');

    foreach (array_diff(LIVE_UPDATE_ORDER_LINE_KEPT, ['qty']) as $field) {
        expect($after[$field])->toEqual($this->productLine[$field], "{$field} changed.");
    }
});

it('refuses to change the type of a catalogue line', function () {
    $this->callTool(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->productLine['id'], 'product_type' => 1 - $this->product['type']])
        ->assertHasErrors(['is a catalogue product, whose type cannot be changed']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a line of another order, which Dolibarr itself would rewrite', function () {
    $other = $this->seedOrder($this->customer, [], [['product_type' => 1, 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'desc' => 'Other order line']], -1);
    $foreign = $this->raw->get("orders/{$other}")['lines'][0];

    $this->callTool(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $foreign['id'], 'qty' => 7])
        ->assertHasErrors(["has no line {$foreign['id']}."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("orders/{$other}")['lines'][0]['qty'])->toBe('1');
});

it('refuses a line of an order that is not a draft', function (int $status) {
    $this->raw->put("orders/{$this->order}", ['status' => $status]);

    $this->callTool(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->service['id'], 'qty' => 9])
        ->assertHasErrors(["is not a draft (status {$status})"]);

    expect(($this->line)($this->service['id'])['qty'])->toBe('2');
})->with([1, 3, -1]);

it('reports an order that does not exist', function () {
    $this->callTool(UpdateOrderLine::class, ['order_id' => 999999999, 'line_id' => 1, 'qty' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->service['id'], ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'product change' => [['product_id' => 1], 'Unknown argument(s): product_id.'],
    'date change' => [['date_start' => '2026-12-01'], 'Unknown argument(s): date_start.'],
    'VAT rate with a code' => [['tva_tx' => '11 (TGC)'], 'tva tx'],
    'VAT above 100' => [['tva_tx' => 200], 'tva tx'],
    'negative discount' => [['remise_percent' => -1], 'remise percent'],
    'type outside the list' => [['product_type' => 9], 'The product_type argument must be one of: 0, 1.'],
    'empty description' => [['desc' => ''], 'desc'],
    'line 0' => [['line_id' => 0, 'qty' => 1], 'line id'],
]);
