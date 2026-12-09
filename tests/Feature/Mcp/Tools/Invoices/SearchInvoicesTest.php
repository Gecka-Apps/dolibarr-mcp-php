<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\SearchInvoices;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['facture.lire', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'invoices', [$this->dolibarrFixture('invoice/detail')]);
});

it('lists the invoices of a customer in the standard fields', function () {
    $page = DolibarrServer::tool(SearchInvoices::class, ['socid' => 59])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'invoices',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => implode(',', EntityDefinition::of('invoice')->standard()),
            'sqlfilters' => '(t.fk_soc:=:59)',
        ],
    ]])
        ->and($page['count'])->toBe(1)
        ->and(array_keys($page['items'][0]))->toEqualCanonicalizing(EntityDefinition::of('invoice')->standard())
        ->and($page['items'][0])->toMatchArray(['id' => '36511', 'socid' => '59', 'date' => '2026-03-05'])
        ->and(array_keys($page['items'][0]['lines'][0]))->toEqualCanonicalizing(EntityDefinition::of('invoice')->lineFields());
});

it('filters on the third party column for a user restricted to their own customers', function () {
    $this->actAsMcpUser($this->mcpUser(), ['facture.lire']);

    DolibarrServer::tool(SearchInvoices::class, ['socid' => 59, 'status' => 'unpaid'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => '(t.fk_soc:=:59)', 'status' => 'unpaid'])
        ->and($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids');
});

it('filters on a status of the invoice API', function (string $status) {
    DolibarrServer::tool(SearchInvoices::class, ['socid' => 59, 'status' => $status, 'page' => 3, 'limit' => 5])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['status' => $status, 'page' => 2, 'limit' => 5]);
})->with(['draft', 'unpaid', 'paid', 'cancelled']);

it('returns the requested fields only', function () {
    $page = DolibarrServer::tool(SearchInvoices::class, ['socid' => 59, 'fields' => 'id,ref,online_payment_url'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,ref,online_payment_url')
        ->and($page['items'][0])->toBe(['id' => '36511', 'ref' => 'REF-0005', 'online_payment_url' => 'https://erp.example.test/online_payment_url/1']);
});

it('returns an empty page when the customer has no invoice', function () {
    $this->dolibarr->respond('GET', 'invoices', []);

    DolibarrServer::tool(SearchInvoices::class, ['socid' => 59])->assertSee('{"count":0,"page":1,"items":[]}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SearchInvoices::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no customer' => [[], 'socid'],
    'customer zero' => [['socid' => 0], 'socid'],
    'customer name' => [['socid' => 'Acme'], 'socid'],
    'numeric status' => [['socid' => 59, 'status' => 1], 'The status argument must be one of: draft, unpaid, paid, cancelled.'],
    'unknown status' => [['socid' => 59, 'status' => 'validated'], 'The status argument must be one of: draft, unpaid, paid, cancelled.'],
    'SQL sort column' => [['socid' => 59, 'sortfield' => 't.datef'], 'The sortfield argument must be one of:'],
    'unknown argument' => [['socid' => 59, 'ref' => 'FA2601'], 'Unknown argument(s): ref.'],
]);

it('keeps the other Dolibarr failures as errors', function () {
    $this->dolibarr->respond('GET', 'invoices', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(SearchInvoices::class, ['socid' => 59])->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden']);
});
