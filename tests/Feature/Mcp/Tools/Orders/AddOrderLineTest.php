<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\AddOrderLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['commande.creer']);
    $this->order = $this->dolibarrFixture('order/detail');
    $this->dolibarr->respond('GET', 'orders/62', $this->order);
    $this->dolibarr->respond('POST', 'orders/62/lines', 493);
});

it('adds a free line with its type', function () {
    DolibarrServer::tool(AddOrderLine::class, [
        'order_id' => 62, 'desc' => 'Installation', 'qty' => 2, 'subprice' => 4500, 'tva_tx' => 11, 'product_type' => 1,
    ])->assertOk()->assertSee('{"order_id":62,"line_id":493}');

    expect($this->dolibarr->calls[1])->toBe([
        'method' => 'POST',
        'path' => 'orders/62/lines',
        'data' => ['desc' => 'Installation', 'qty' => 2.0, 'subprice' => 4500.0, 'tva_tx' => 11.0, 'rang' => 3, 'product_type' => 1],
    ]);
});

it('adds a catalogue product without a type, with a discount', function () {
    DolibarrServer::tool(AddOrderLine::class, [
        'order_id' => 62, 'product_id' => 157, 'qty' => 1.5, 'subprice' => 1200.5, 'tva_tx' => 0, 'remise_percent' => 10,
    ])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe([
        'desc' => '', 'qty' => 1.5, 'subprice' => 1200.5, 'tva_tx' => 0.0, 'rang' => 3, 'remise_percent' => 10.0, 'fk_product' => 157,
    ]);
});

it('refuses a line on an order that is not a draft', function () {
    $this->dolibarr->respond('GET', 'orders/62', [...$this->order, 'status' => '1']);

    DolibarrServer::tool(AddOrderLine::class, ['order_id' => 62, 'desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0])
        ->assertHasErrors(['Order REF-0002 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an incomplete or contradictory line before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddOrderLine::class, ['order_id' => 62, 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'free line without description' => [['product_type' => 1], 'A free line needs a description'],
    'free line without type' => [['desc' => 'Installation'], 'A free line needs its type'],
    'product with a type' => [['product_id' => 157, 'product_type' => 1], 'product_type is taken from the product'],
    'type outside the list' => [['desc' => 'x', 'product_type' => 2], 'The product_type argument must be one of: 0, 1.'],
    'VAT above 100' => [['desc' => 'x', 'product_type' => 0, 'tva_tx' => 120], 'tva tx'],
    'negative discount' => [['desc' => 'x', 'product_type' => 0, 'remise_percent' => -5], 'remise percent'],
    'quantity as text' => [['desc' => 'x', 'product_type' => 0, 'qty' => 'two'], 'qty'],
    'Python product argument' => [['desc' => 'x', 'product_type' => 0, 'fk_product' => 157], 'Unknown argument(s): fk_product.'],
]);

it('requires quantity, unit price and VAT rate', function (string $missing) {
    $arguments = ['order_id' => 62, 'desc' => 'x', 'product_type' => 0, 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11];
    unset($arguments[$missing]);

    DolibarrServer::tool(AddOrderLine::class, $arguments)->assertHasErrors([str_replace('_', ' ', $missing)]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['qty', 'subprice', 'tva_tx', 'order_id']);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'orders/62/lines', new DolibarrApiException('Bad Request: ErrorStockIsNotEnoughToAddProductOnOrder', 400));

    DolibarrServer::tool(AddOrderLine::class, ['order_id' => 62, 'product_id' => 157, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 400): Bad Request: ErrorStockIsNotEnoughToAddProductOnOrder']);
});
