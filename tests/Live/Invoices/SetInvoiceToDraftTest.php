<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Invoices\SetInvoiceToDraft;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->invoiceId = $this->liveDraftInvoice($this->liveCustomer());
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('sets a validated invoice without payment back to draft, keeping its number', function () {
    $this->liveValidate($this->invoiceId);
    $ref = $this->raw->get("invoices/{$this->invoiceId}")['ref'];

    $invoice = $this->callTool(SetInvoiceToDraft::class, ['invoice_id' => $this->invoiceId])->assertOk()->json();

    expect($invoice)->toMatchArray(['id' => (string) $this->invoiceId, 'status' => '0', 'ref' => $ref])
        ->and($this->raw->get("invoices/{$this->invoiceId}")['status'])->toBe('0');
});

it('refuses a draft, without calling Dolibarr to change it', function () {
    $this->callTool(SetInvoiceToDraft::class, ['invoice_id' => $this->invoiceId])
        ->assertHasErrors(['is draft: only unpaid invoices can be set back to draft.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(SetInvoiceToDraft::class, ['invoice_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SetInvoiceToDraft::class, $arguments, $message);
})->with([
    'no invoice' => [[], 'invoice id'],
    'warehouse -1' => [['invoice_id' => 1, 'warehouse_id' => -1], 'warehouse id'],
    'Python warehouse name' => [['invoice_id' => 1, 'idwarehouse' => -1], 'Unknown argument(s): idwarehouse.'],
]);
