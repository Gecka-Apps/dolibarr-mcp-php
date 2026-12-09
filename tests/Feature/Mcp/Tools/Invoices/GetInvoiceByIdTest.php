<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetInvoiceById;
use App\Support\Settings;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['facture.lire']);
    $this->dolibarr->respond('GET', 'invoices/36511', $this->dolibarrFixture('invoice/detail'));
});

it('reads the invoice with its lines in a single call', function () {
    $invoice = DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'invoices/36511', 'data' => []]])
        ->and($invoice)->toMatchArray([
            'id' => '36511',
            'ref' => 'REF-0005',
            'note_private' => 'Note private 1',
            'note_public' => 'Note public 1',
        ])
        ->and($invoice['lines'])->toHaveCount(3);
});

it('leaves the payment link out unless it is named', function () {
    DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511])
        ->assertOk()
        ->assertDontSee('online_payment_url');

    DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511, 'fields' => 'id,online_payment_url'])
        ->assertSee('{"id":"36511","online_payment_url":"https://erp.example.test/online_payment_url/1"}');
});

it('writes calendar dates in the zone of the Dolibarr server and date-times with its offset', function () {
    $invoice = DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511])->json();

    expect($invoice)->toMatchArray([
        'date' => '2026-03-05',
        'date_lim_reglement' => '2026-03-06',
        'date_validation' => '2026-03-05T10:37:55+11:00',
        'date_creation' => '2026-02-03T11:30:02+11:00',
        'date_pointoftax' => null,
        'date_closing' => null,
    ])
        ->and($invoice['lines'][0])->toMatchArray([
            'date_start' => '2026-04-03T00:00:00+11:00',
            'date_end' => '2027-04-02T00:00:00+11:00',
        ])
        ->and($invoice['lines'][2])->toMatchArray(['date_start' => null, 'date_end' => null]);
});

it('writes the dates in the zone chosen in the settings', function (?string $zone, array $expected) {
    app()->forgetInstance(DolibarrDates::class);
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, $zone);

    $invoice = DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511, 'fields' => 'date,date_validation'])->json();

    expect($invoice)->toEqual($expected);
})->with([
    'chosen zone' => ['America/Martinique', ['date' => '2026-03-04', 'date_validation' => '2026-03-04T19:37:55-04:00']],
    'no zone chosen' => [null, ['date' => '2026-03-04', 'date_validation' => '2026-03-04T23:37:55+00:00']],
]);

it('reduces the lines to the line fields, even when they are named', function (?string $fields) {
    $invoice = DolibarrServer::tool(GetInvoiceById::class, array_filter(['invoice_id' => 36511, 'fields' => $fields]))->json();

    foreach ($invoice['lines'] as $line) {
        expect(array_keys($line))->toEqualCanonicalizing(EntityDefinition::of('invoice')->lineFields());
    }

    expect($invoice['lines'][0])->toMatchArray([
        'id' => '43203',
        'product_ref' => 'PRODUCT_REF-0002',
        'qty' => '12',
        'subprice' => '6115.97000000',
        'total_ht' => '2586.18000000',
    ]);
})->with(['default fields' => null, 'named fields' => 'id,ref,total_ttc,lines']);

it('refuses the requested fields the invoice does not carry, naming them', function () {
    DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511, 'fields' => 'ref,totalttc,lines,line_count'])
        ->assertHasErrors(['Unknown field(s): totalttc, line_count.']);
});

it('keeps a requested field that is empty', function () {
    $invoice = DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511, 'fields' => 'ref,fk_project'])->assertOk()->json();

    expect($invoice)->toEqual(['ref' => 'REF-0005', 'fk_project' => null]);
});

it('shapes the invoice to the requested fields', function () {
    DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 36511, 'fields' => 'ref,total_ttc,date'])
        ->assertSee('{"ref":"REF-0005","total_ttc":"5766.66000000","date":"2026-03-05"}');
});

it('reports a missing invoice', function () {
    $this->dolibarr->respond('GET', 'invoices/9', new DolibarrApiException('Not Found: Invoice not found', 404));

    DolibarrServer::tool(GetInvoiceById::class, ['invoice_id' => 9])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Invoice not found']);
});

it('refuses an id that cannot exist', function (array $arguments) {
    DolibarrServer::tool(GetInvoiceById::class, $arguments)->assertHasErrors(['invoice id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[]],
    'zero' => [['invoice_id' => 0]],
    'negative' => [['invoice_id' => -4]],
    'reference' => [['invoice_id' => 'FA2603-0001']],
]);
