<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\DeleteInvoice;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['facture.supprimer']);
    $this->dolibarr->respond('GET', 'invoices/37062', $this->dolibarrFixture('invoice/draft'));
    $this->dolibarr->respond('DELETE', 'invoices/37062', ['success' => ['code' => 200, 'message' => 'Invoice deleted']]);
});

it('deletes the invoice and names what was deleted', function () {
    $draft = $this->dolibarrFixture('invoice/draft');
    $deleted = DolibarrServer::tool(DeleteInvoice::class, ['invoice_id' => 37062])->assertOk()->json()['deleted'];

    expect($deleted)->toEqualCanonicalizing(array_intersect_key($draft, array_flip(['id', 'ref', 'ref_client', 'socid', 'status', 'total_ht', 'total_tva', 'total_ttc'])))
        ->and($deleted['id'])->toBe('37062')
        ->and(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE']);
});

it('reports an invoice Dolibarr will not erase', function () {
    $this->dolibarr->respond('DELETE', 'invoices/37062', new DolibarrApiException('Forbidden: Invoice not erasable', 403));

    DolibarrServer::tool(DeleteInvoice::class, ['invoice_id' => 37062])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Invoice not erasable']);
});

it('reports a missing invoice without trying to delete it', function () {
    $this->dolibarr->respond('GET', 'invoices/9', new DolibarrApiException('Not Found: Invoice not found', 404));

    DolibarrServer::tool(DeleteInvoice::class, ['invoice_id' => 9])->assertHasErrors(['HTTP 404']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments) {
    DolibarrServer::tool(DeleteInvoice::class, $arguments)->assertHasErrors(['invoice id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[]],
    'zero' => [['invoice_id' => 0]],
    'reference' => [['invoice_id' => 'FA2612-0001']],
]);
