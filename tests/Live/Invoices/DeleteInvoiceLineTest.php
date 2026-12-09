<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Invoices\DeleteInvoiceLine;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->invoiceId = $this->liveDraftInvoice($this->liveCustomer());
    $this->lines = fn(int $id): array => $this->raw->get("invoices/{$id}")['lines'];
    $this->lineId = (int) ($this->lines)($this->invoiceId)[0]['id'];
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('deletes the line and returns it with the new totals', function () {
    $result = $this->callTool(DeleteInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId])->assertOk()->json();
    $stored = $this->raw->get("invoices/{$this->invoiceId}");

    expect(array_column($stored['lines'], 'desc'))->toBe(['MCP live test goods'])
        ->and($result['deleted_line'])->toMatchArray(['id' => (string) $this->lineId, 'description' => 'MCP live test service'])
        ->and($result['invoice'])->toMatchArray(['id' => (string) $this->invoiceId, 'total_ht' => $stored['total_ht']])
        ->and((float) $stored['total_ht'])->toBe(500.0);
});

it('refuses a line of another invoice, deleting nothing', function () {
    $other = $this->liveDraftInvoice($this->liveCustomer());

    $this->callTool(DeleteInvoiceLine::class, ['invoice_id' => $other, 'line_id' => $this->lineId])->assertHasErrors(["has no line {$this->lineId}."]);

    expect(($this->lines)($this->invoiceId))->toHaveCount(2)
        ->and(($this->lines)($other))->toHaveCount(2);
});

it('refuses a validated invoice', function () {
    $this->liveValidate($this->invoiceId);

    $this->callTool(DeleteInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId])
        ->assertHasErrors(['is not a draft (status 1): only a draft can be changed.']);

    expect(($this->lines)($this->invoiceId))->toHaveCount(2);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(DeleteInvoiceLine::class, ['invoice_id' => 999999999, 'line_id' => $this->lineId])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteInvoiceLine::class, $arguments, $message);
})->with([
    'no line' => [['invoice_id' => 1], 'line id'],
    'no invoice' => [['line_id' => 1], 'invoice id'],
    'line as text' => [['invoice_id' => 1, 'line_id' => 'last'], 'line id'],
    'every line' => [['invoice_id' => 1, 'line_id' => 1, 'all' => true], 'Unknown argument(s): all.'],
]);
