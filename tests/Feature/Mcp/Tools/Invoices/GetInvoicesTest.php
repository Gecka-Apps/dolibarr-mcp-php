<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetInvoices;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['facture.lire']);
});

it('lists invoices with the summary properties and calendar dates', function () {
    $this->dolibarr->respond('GET', 'invoices', $this->dolibarrFixture('invoice/list'));

    $page = DolibarrServer::tool(GetInvoices::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'invoices',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,ref,socid,date,date_lim_reglement,total_ht,total_tva,total_ttc,paye,status',
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['items'][0])->toMatchArray([
            'id' => '37008',
            'ref' => 'REF-0001',
            'status' => '0',
            'date' => '2026-12-01',
            'date_lim_reglement' => '2026-12-02',
        ]);
});

it('filters on a status of the invoice API', function (string $status) {
    DolibarrServer::tool(GetInvoices::class, ['status' => $status, 'page' => 2, 'limit' => 50])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 50,
        'page' => 1,
        'status' => $status,
    ]);
})->with(['draft', 'unpaid', 'paid', 'cancelled']);

it('refuses any other status, listing the accepted ones', function (mixed $status) {
    DolibarrServer::tool(GetInvoices::class, ['status' => $status])
        ->assertHasErrors(['The status argument must be one of: draft, unpaid, paid, cancelled.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['bogus', 'validated', 'PAID']);

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetInvoices::class, ['sortfield' => $field])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sortfield' => $column, 'sortorder' => 'ASC']);
})->with([
    'date' => ['date', 't.datef'],
    'reference' => ['ref', 't.ref'],
    'amount' => ['total_ttc', 't.total_ttc'],
    'status' => ['status', 't.fk_statut'],
]);

it('refuses the SQL column of a field', function () {
    DolibarrServer::tool(GetInvoices::class, ['sortfield' => 't.datef'])->assertHasErrors(['The sortfield argument must be one of: id, ref,']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('asks Dolibarr for the lines when they are requested and reduces them', function () {
    $this->dolibarr->respond('GET', 'invoices', $this->dolibarrFixture('invoice/list-with-lines'));

    $page = DolibarrServer::tool(GetInvoices::class, ['fields' => 'id,ref,total_ttc,lines'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,ref,total_ttc,lines')
        ->and(array_keys($page['items'][0]))->toBe(['id', 'ref', 'total_ttc', 'lines'])
        ->and($page['items'][0]['lines'])->toHaveCount(1)
        ->and(array_keys($page['items'][0]['lines'][0]))->toEqualCanonicalizing(EntityDefinition::of('invoice')->lineFields());
});

it('refuses a misspelt field next to the lines, naming it', function () {
    $this->dolibarr->respond('GET', 'invoices', $this->dolibarrFixture('invoice/list-with-lines'));

    DolibarrServer::tool(GetInvoices::class, ['fields' => 'id,ref,total_ttc,lines,line_count'])
        ->assertHasErrors(['Unknown field(s): line_count.']);
});

it('treats a non-list answer as an empty page', function () {
    $this->dolibarr->respond('GET', 'invoices', null);

    DolibarrServer::tool(GetInvoices::class)->assertSee('{"count":0,"page":1,"items":[]}');
});

it('returns an empty page when Dolibarr finds no invoice', function () {
    $this->dolibarr->respond('GET', 'invoices', new DolibarrApiException('Not Found: No invoice found', 404));

    DolibarrServer::tool(GetInvoices::class, ['status' => 'paid'])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
});

it('keeps the other Dolibarr failures as errors', function () {
    $this->dolibarr->respond('GET', 'invoices', new DolibarrApiException('Forbidden: Access denied', 403));

    DolibarrServer::tool(GetInvoices::class)
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Access denied']);
});
