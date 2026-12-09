<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Invoices\ValidateInvoice;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->customerId = $this->liveCustomer();
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('validates a draft, which gets its number, and returns it', function () {
    $id = $this->liveDraftInvoice($this->customerId);

    $invoice = $this->callTool(ValidateInvoice::class, ['invoice_id' => $id])->assertOk()->json();
    $stored = $this->raw->get("invoices/{$id}");

    expect($invoice)->toMatchArray(['id' => (string) $id, 'status' => '1', 'ref' => $stored['ref']])
        ->and($stored['status'])->toBe('1')
        ->and($stored['ref'])->not->toStartWith('(PROV')
        ->and(array_diff(array_keys($invoice), EntityDefinition::of('invoice')->standard()))->toBe([])
        ->and($invoice)->not->toHaveKey('online_payment_url');

    $this->assertNoRawTimestamps($invoice, 'invoice');
});

it('refuses an invoice already validated, without calling the validation', function () {
    $id = $this->liveDraftInvoice($this->customerId);
    $this->liveValidate($id);

    $this->callTool(ValidateInvoice::class, ['invoice_id' => $id])->assertHasErrors(['is unpaid: only draft invoices can be validated.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports the refusal of Dolibarr for a draft without lines', function () {
    $id = $this->trackInvoice((int) $this->raw->post('invoices', ['socid' => $this->customerId]));

    $this->callTool(ValidateInvoice::class, ['invoice_id' => $id])->assertHasErrors(['Dolibarr refused the request']);

    expect($this->raw->get("invoices/{$id}")['status'])->toBe('0');
});

it('reports an invoice that does not exist', function () {
    $this->callTool(ValidateInvoice::class, ['invoice_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(ValidateInvoice::class, $arguments, $message);
})->with([
    'no invoice' => [[], 'invoice id'],
    'warehouse zero' => [['invoice_id' => 1, 'warehouse_id' => 0], 'warehouse id'],
    'warehouse name' => [['invoice_id' => 1, 'warehouse_id' => 'Main'], 'warehouse id'],
    'trigger switch' => [['invoice_id' => 1, 'not_trigger' => 1], 'Unknown argument(s): not_trigger.'],
    'forced number' => [['invoice_id' => 1, 'force_number' => 'FA9999'], 'Unknown argument(s): force_number.'],
]);
