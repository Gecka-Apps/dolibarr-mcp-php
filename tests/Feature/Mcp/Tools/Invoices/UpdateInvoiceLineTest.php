<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\UpdateInvoiceLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['facture.creer']);
    $this->draft = $this->dolibarrFixture('invoice/draft');
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);
    $this->dolibarr->respond('PUT', 'invoices/37062/lines/44169', $this->draft);
});

it('sends every field of the current line with the change', function () {
    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, 'qty' => 5])->assertOk();

    expect($this->dolibarr->calls[1])->toBe([
        'method' => 'PUT',
        'path' => 'invoices/37062/lines/44169',
        'data' => [
            'price_base_type' => 'HT',
            'desc' => 'Desc 1',
            'subprice' => '8673.78000000',
            'qty' => 5,
            'remise_percent' => '0',
            'date_start' => 1767186000,
            'date_end' => 1798635600,
            'tva_tx' => '11.000',
            'localtax1_tx' => '0.000',
            'localtax2_tx' => '0.000',
            'info_bits' => '0',
            'product_type' => '1',
            'fk_parent_line' => null,
            'fk_fournprice' => null,
            'pa_ht' => '0.00000000',
            'label' => null,
            'special_code' => '0',
            'array_options' => ['options_geckalok_fk_rentalline' => null],
            'situation_percent' => '100',
            'fk_unit' => null,
            'multicurrency_subprice' => '8673.78000000',
            'ref_ext' => '',
            'rang' => '3',
        ],
    ]);
});

it('applies every change given', function () {
    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, 'desc' => 'Hosting 2027', 'qty' => 1.5, 'subprice' => 1200, 'tva_tx' => 22])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toMatchArray(['desc' => 'Hosting 2027', 'qty' => 1.5, 'subprice' => 1200, 'tva_tx' => 22]);
});

it('changes the discount and the type of a free line', function () {
    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, 'remise_percent' => 15, 'product_type' => 0])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toMatchArray(['remise_percent' => 15, 'product_type' => 0]);
});

it('refuses a new type on a line of a catalogue product', function () {
    $this->draft['lines'][0]['fk_product'] = '157';
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);

    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, 'product_type' => 0])
        ->assertHasErrors(['The line 44169 is a catalogue product, whose type cannot be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('lets Dolibarr derive the price in the invoice currency from a new unit price', function () {
    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, 'subprice' => 1200])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toMatchArray(['subprice' => 1200, 'multicurrency_subprice' => null]);
});

it('keeps the VAT code of the line unless a new rate is given', function (array $change, string|int $expected) {
    $this->draft['lines'][0]['vat_src_code'] = 'TGC11';
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);

    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, ...$change])->assertOk();

    expect($this->dolibarr->calls[1]['data']['tva_tx'])->toBe($expected);
})->with([
    'rate unchanged' => [['qty' => 2], '11.000 (TGC11)'],
    'new rate' => [['tva_tx' => 22], 22],
]);

it('returns the updated line, reduced and dated, and the new totals', function () {
    $result = DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, 'qty' => 5])->assertOk()->json();

    expect(array_keys($result))->toBe(['line', 'invoice'])
        ->and(array_keys($result['line']))->toEqualCanonicalizing(EntityDefinition::of('invoice')->lineFields())
        ->and($result['line'])->toMatchArray(['id' => '44169', 'date_start' => '2026-01-01T00:00:00+11:00'])
        ->and($result['invoice'])->toBe([
            'id' => '37062', 'ref' => 'REF-0001', 'status' => '0',
            'total_ht' => '2980.00000000', 'total_tva' => '5652.09000000', 'total_ttc' => '6626.95000000',
        ]);
});

it('refuses a line of another invoice', function () {
    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 43203, 'qty' => 5])
        ->assertHasErrors(['Invoice REF-0001 has no line 43203.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an invoice that is not a draft', function () {
    $this->dolibarr->respond('GET', 'invoices/36511', $this->dolibarrFixture('invoice/detail'));

    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 36511, 'line_id' => 43203, 'qty' => 5])
        ->assertHasErrors(['Invoice REF-0005 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a call that changes nothing, and invalid arguments, before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no change' => [[], 'Nothing to change: give at least one of desc, qty, subprice, tva_tx, remise_percent, product_type.'],
    'VAT rate above 100' => [['tva_tx' => 120], 'tva tx'],
    'discount above 100' => [['remise_percent' => 120], 'remise percent'],
    'unknown type' => [['product_type' => 2], 'The product_type argument must be one of: 0, 1.'],
    'product change' => [['product_id' => 157], 'Unknown argument(s): product_id.'],
    'line id as text' => [['line_id' => 'first', 'qty' => 1], 'line id'],
]);
