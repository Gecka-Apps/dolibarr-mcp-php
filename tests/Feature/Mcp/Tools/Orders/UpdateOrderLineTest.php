<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\UpdateOrderLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Every field Dolibarr reads on a line update, as line 755 of the fixture holds them. */
const UPDATE_ORDER_LINE_CURRENT = [
    'desc' => 'Desc 3',
    'subprice' => '4909.54000000',
    'qty' => '1',
    'remise_percent' => '0',
    'tva_tx' => '22.000',
    'localtax1_tx' => '0.000',
    'localtax2_tx' => '0.000',
    'price_base_type' => 'HT',
    'info_bits' => '0',
    'date_start' => 1796168208,
    'date_end' => 1798760208,
    'product_type' => '1',
    'fk_parent_line' => null,
    'fk_fournprice' => null,
    'pa_ht' => '0.00000000',
    'label' => null,
    'special_code' => '0',
    'fk_unit' => null,
    'multicurrency_subprice' => '4909.54000000',
    'ref_ext' => '',
    'rang' => '0',
];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['commande.creer']);
    $this->order = $this->dolibarrFixture('order/detail');
    $this->dolibarr->respond('GET', 'orders/62', $this->order);
    $this->dolibarr->respond('PUT', 'orders/62/lines/755', $this->order);
});

it('sends every field of the current line with the change applied', function () {
    $result = DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, 'qty' => 3])->assertOk()->json();

    expect($this->dolibarr->calls[1]['method'])->toBe('PUT')
        ->and($this->dolibarr->calls[1]['path'])->toBe('orders/62/lines/755')
        ->and($this->dolibarr->calls[1]['data'])->toEqual([...UPDATE_ORDER_LINE_CURRENT, 'qty' => 3])
        ->and($result)->toHaveKeys(['id', 'ref', 'total_ht', 'total_ttc', 'lines'])
        ->and($result['lines'][1]['date_start'])->toBe('2026-12-02T10:36:48+11:00');
});

it('recomputes the currency unit price when the unit price changes', function () {
    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, 'subprice' => 3000, 'desc' => 'Renamed'])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toEqual([
        ...UPDATE_ORDER_LINE_CURRENT,
        'subprice' => 3000,
        'desc' => 'Renamed',
        'multicurrency_subprice' => 0,
    ]);
});

it('keeps the VAT source code with an unchanged rate and drops it with a new one', function () {
    $order = $this->order;
    $order['lines'][1]['vat_src_code'] = 'TGC22';
    $this->dolibarr->respond('GET', 'orders/62', $order);

    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, 'qty' => 2])->assertOk();
    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, 'tva_tx' => 11])->assertOk();

    expect($this->dolibarr->calls[1]['data']['tva_tx'])->toBe('22.000 (TGC22)')
        ->and($this->dolibarr->calls[3]['data']['tva_tx'])->toBe(11);
});

it('sends an empty line date as null', function () {
    $this->dolibarr->respond('PUT', 'orders/62/lines/754', $this->order);

    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 754, 'remise_percent' => 5])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toMatchArray(['date_start' => null, 'date_end' => null, 'remise_percent' => 5]);
});

it('refuses a line that is not on the order, without writing', function () {
    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 479, 'qty' => 7])
        ->assertHasErrors(['has no line 479.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an order that is not a draft, without writing', function () {
    $this->dolibarr->respond('GET', 'orders/62', [...$this->order, 'status' => '3']);

    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, 'qty' => 7])
        ->assertHasErrors(['is not a draft (status 3)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses to change the type of a catalogue product line', function () {
    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 754, 'product_type' => 0])
        ->assertHasErrors(['The line 754 is a catalogue product, whose type cannot be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports a line Dolibarr did not update', function () {
    $this->dolibarr->respond('PUT', 'orders/62/lines/755', false);

    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, 'qty' => 2])
        ->assertHasErrors(['Dolibarr did not update the line 755 of the order 62.']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateOrderLine::class, ['order_id' => 62, 'line_id' => 755, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'product change' => [['product_id' => 157], 'Unknown argument(s): product_id.'],
    'VAT rate as text' => [['tva_tx' => 'TGC'], 'tva tx'],
    'discount above 100' => [['remise_percent' => 150], 'remise percent'],
    'line id 0' => [['line_id' => 0, 'qty' => 1], 'line id'],
]);
