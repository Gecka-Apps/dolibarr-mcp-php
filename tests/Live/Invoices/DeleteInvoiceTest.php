<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Invoices\DeleteInvoice;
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

it('deletes a draft and names it', function () {
    $result = $this->callTool(DeleteInvoice::class, ['invoice_id' => $this->invoiceId])->assertOk()->json();

    expect($result['deleted'])->toMatchArray(['id' => (string) $this->invoiceId, 'status' => '0'])
        ->and($result['deleted']['ref'])->toStartWith('(PROV')
        ->and(fn() => $this->raw->get("invoices/{$this->invoiceId}"))->toThrow(DolibarrApiException::class);

    fwrite(STDERR, "Live suite: delete_invoice deleted invoice {$this->invoiceId}\n");
});

it('deletes the last validated invoice, which Dolibarr still erases', function () {
    $this->liveValidate($this->invoiceId);

    $result = $this->callTool(DeleteInvoice::class, ['invoice_id' => $this->invoiceId])->assertOk()->json();

    expect($result['deleted']['status'])->toBe('1')
        ->and(fn() => $this->raw->get("invoices/{$this->invoiceId}"))->toThrow(DolibarrApiException::class);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(DeleteInvoice::class, ['invoice_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteInvoice::class, $arguments, $message);
})->with([
    'missing' => [[], 'invoice id'],
    'zero' => [['invoice_id' => 0], 'invoice id'],
    'reference' => [['invoice_id' => '(PROV1)'], 'invoice id'],
    'list' => [['invoice_id' => [1, 2]], 'invoice id'],
    'force flag' => [['invoice_id' => 1, 'force' => true], 'Unknown argument(s): force.'],
]);
