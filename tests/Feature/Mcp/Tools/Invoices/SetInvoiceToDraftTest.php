<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\SetInvoiceToDraft;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['facture.creer']);
    $this->invoice = $this->dolibarrFixture('invoice/detail');
    $this->dolibarr->respond('GET', 'invoices/36511', $this->invoice);
    $this->dolibarr->respond('POST', 'invoices/36511/settodraft', [...$this->invoice, 'status' => '0']);
});

it('sets a validated invoice without payment back to draft', function () {
    $invoice = DolibarrServer::tool(SetInvoiceToDraft::class, ['invoice_id' => 36511])->assertOk()->json();

    expect($this->dolibarr->calls[1])->toBe(['method' => 'POST', 'path' => 'invoices/36511/settodraft', 'data' => []])
        ->and(array_keys($invoice))->toEqualCanonicalizing(EntityDefinition::of('invoice')->standard())
        ->and($invoice)->toMatchArray(['ref' => 'REF-0005', 'status' => '0']);
});

it('passes the warehouse the products return to', function () {
    DolibarrServer::tool(SetInvoiceToDraft::class, ['invoice_id' => 36511, 'warehouse_id' => 3])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['idwarehouse' => 3]);
});

it('refuses an invoice that is not validated and unpaid', function (string $status, string $name) {
    $this->dolibarr->respond('GET', 'invoices/36511', [...$this->invoice, 'status' => $status]);

    DolibarrServer::tool(SetInvoiceToDraft::class, ['invoice_id' => 36511])
        ->assertHasErrors(["Invoice REF-0005 is {$name}: only unpaid invoices can be set back to draft."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['0', 'draft'], ['2', 'paid'], ['3', 'cancelled']]);

it('refuses an invoice with a payment, a credit note or a deposit applied', function (string $field) {
    $this->dolibarr->respond('GET', 'invoices/36511', [...$this->invoice, $field => '100']);

    DolibarrServer::tool(SetInvoiceToDraft::class, ['invoice_id' => 36511])
        ->assertHasErrors(['Invoice REF-0005 has payments, credit notes or deposits applied: it cannot be set back to draft.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['totalpaid', 'totalcreditnotes', 'totaldeposits']);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SetInvoiceToDraft::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no invoice' => [[], 'invoice id'],
    'Dolibarr warehouse default' => [['invoice_id' => 36511, 'warehouse_id' => -1], 'warehouse id'],
    'Python warehouse name' => [['invoice_id' => 36511, 'idwarehouse' => 1], 'Unknown argument(s): idwarehouse.'],
]);
