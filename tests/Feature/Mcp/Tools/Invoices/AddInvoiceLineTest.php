<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\AddInvoiceLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['facture.creer']);
    $this->draft = $this->dolibarrFixture('invoice/draft');
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);
    $this->dolibarr->respond('POST', 'invoices/37062/lines', 44171);
});

it('adds a free-text line after the others and returns its id', function () {
    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 37062, 'desc' => 'Support', 'qty' => 3, 'subprice' => 4500, 'tva_tx' => 11, 'product_type' => 1])
        ->assertOk()
        ->assertSee('{"line_id":44171}');

    expect($this->dolibarr->calls[1])->toBe([
        'method' => 'POST',
        'path' => 'invoices/37062/lines',
        'data' => ['desc' => 'Support', 'qty' => 3, 'subprice' => 4500, 'tva_tx' => 11, 'product_type' => 1, 'rang' => 5],
    ]);
});

it('ranks the line above both the highest rank and the number of lines', function (array $ranks, int $expected) {
    $this->draft['lines'] = array_map(fn(int $rank): array => ['id' => (string) (100 + $rank), 'rang' => (string) $rank], $ranks);
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);

    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 37062, 'desc' => 'Support', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 1])->assertOk();

    expect($this->dolibarr->calls[1]['data']['rang'])->toBe($expected);
})->with([
    'no line' => [[], 1],
    'lines at rank 0' => [[0, 0, 0], 4],
    'ranks from 1' => [[1, 2], 3],
    'ranks with gaps' => [[2, 9], 10],
]);

it('sends a product line with the product id and without a type', function () {
    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 37062, 'desc' => 'Router', 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 22, 'product_id' => 157])
        ->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['desc' => 'Router', 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 22, 'fk_product' => 157, 'rang' => 5]);
});

it('sends a product line without a description, with a discount', function () {
    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 37062, 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 22, 'remise_percent' => 12.5, 'product_id' => 157])
        ->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['desc' => '', 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 22, 'remise_percent' => 12.5, 'fk_product' => 157, 'rang' => 5]);
});

it('refuses an invoice that is not a draft', function () {
    $this->dolibarr->respond('GET', 'invoices/36511', $this->dolibarrFixture('invoice/detail'));

    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 36511, 'desc' => 'Support', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 1])
        ->assertHasErrors(['Invoice REF-0005 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid lines before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 37062, 'desc' => 'Support', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'free line without type' => [[], 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
    'empty description' => [['desc' => '', 'product_type' => 1], 'desc'],
    'product with a type' => [['product_id' => 157, 'product_type' => 1], 'product_type is taken from the product: do not give it with product_id.'],
    'unknown type' => [['product_type' => 9], 'The product_type argument must be one of: 0, 1.'],
    'discount above 100' => [['product_type' => 1, 'remise_percent' => 101], 'remise percent'],
    'negative VAT rate' => [['product_type' => 1, 'tva_tx' => -5], 'tva tx'],
    'price as text' => [['product_type' => 1, 'subprice' => 'cheap'], 'subprice'],
    'product zero' => [['product_id' => 0], 'product id'],
    'total instead of price' => [['product_type' => 1, 'total_ht' => 100], 'Unknown argument(s): total_ht.'],
    'Python product field name' => [['product_type' => 1, 'fk_product' => 157], 'Unknown argument(s): fk_product.'],
]);

it('refuses a free line without description before calling Dolibarr', function () {
    DolibarrServer::tool(AddInvoiceLine::class, ['invoice_id' => 37062, 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1])
        ->assertHasErrors(['A free line needs a description: give desc, or product_id for a product of the catalogue.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('requires the quantity, unit price and VAT rate', function (string $missing) {
    $arguments = ['invoice_id' => 37062, 'desc' => 'Support', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1];
    unset($arguments[$missing]);

    DolibarrServer::tool(AddInvoiceLine::class, $arguments)->assertHasErrors([str_replace('_', ' ', $missing)]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['invoice_id', 'qty', 'subprice', 'tva_tx']);
