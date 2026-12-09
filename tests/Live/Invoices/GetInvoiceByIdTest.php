<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Invoices\GetInvoiceById;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    $latest = $this->raw->list('invoices', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']);
    $this->invoiceId = (int) ($latest[0]['id'] ?? 0);

    if ($this->invoiceId === 0) {
        $this->markTestSkipped('The instance has no invoice.');
    }
});

it('returns the invoice without its payment link, lines reduced and dates formatted', function () {
    $invoice = $this->callTool(GetInvoiceById::class, ['invoice_id' => $this->invoiceId])->assertOk()->json();

    expect($invoice['id'])->toBe((string) $this->invoiceId)
        ->and($invoice)->not->toHaveKey('online_payment_url')
        ->and($invoice)->toHaveKey('note_private')
        ->and($invoice['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($invoice['lines'])->toBeArray();

    foreach ($invoice['lines'] as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('invoice')->lineFields()))->toBe([]);
    }

    $this->assertNoRawTimestamps($invoice, 'invoice');
    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('keeps the dates of the invoice as Dolibarr shows them', function () {
    $raw = $this->raw->get("invoices/{$this->invoiceId}");
    $invoice = $this->callTool(GetInvoiceById::class, ['invoice_id' => $this->invoiceId, 'fields' => 'date,date_lim_reglement,date_creation'])->json();

    $this->assertConfiguredZoneMatches($raw, ['date', 'date_lim_reglement', 'date_pointoftax', 'retained_warranty_date_limit']);

    expect(strtotime($invoice['date_creation']))->toBe((int) $raw['date_creation']);
});

it('returns the payment link when it is named', function () {
    $invoice = $this->callTool(GetInvoiceById::class, ['invoice_id' => $this->invoiceId, 'fields' => 'id,online_payment_url'])->assertOk()->json();

    expect(array_keys($invoice))->toEqualCanonicalizing(['id', 'online_payment_url']);
});

it('reduces the lines even when the caller names them', function () {
    $invoice = $this->callTool(GetInvoiceById::class, ['invoice_id' => $this->invoiceId, 'fields' => 'id,ref,total_ttc,lines'])->assertOk()->json();

    expect(array_keys($invoice))->toEqualCanonicalizing(['id', 'ref', 'total_ttc', 'lines']);

    foreach ($invoice['lines'] as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('invoice')->lineFields()))->toBe([]);
    }
});

it('keeps the requested fields that are empty on the invoice', function () {
    $raw = $this->raw->get("invoices/{$this->invoiceId}");
    $empty = array_keys(array_filter($raw, fn(mixed $value): bool => $value === null));

    expect($empty)->not->toBe([]);

    $invoice = $this->callTool(GetInvoiceById::class, ['invoice_id' => $this->invoiceId, 'fields' => implode(',', $empty)])->assertOk()->json();

    expect(array_keys($invoice))->toEqualCanonicalizing($empty)
        ->and(array_unique(array_values($invoice)))->toBe([null]);
});

it('refuses the fields the invoice does not have, naming them', function () {
    $this->callTool(GetInvoiceById::class, ['invoice_id' => $this->invoiceId, 'fields' => 'id,bogus,lines,totalttc'])
        ->assertHasErrors(['Unknown field(s): bogus, totalttc.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('reports an invoice that does not exist', function (int $id) {
    $this->callTool(GetInvoiceById::class, ['invoice_id' => $id])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
})->with([999999999, PHP_INT_MAX]);

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetInvoiceById::class, $arguments, $message);
})->with([
    'missing' => [[], 'invoice id'],
    'zero' => [['invoice_id' => 0], 'invoice id'],
    'negative' => [['invoice_id' => -1], 'invoice id'],
    'reference instead of id' => [['invoice_id' => 'FA2611-0001'], 'invoice id'],
    'unknown argument' => [['invoice_id' => 1, 'ref' => 'FA2611-0001'], 'Unknown argument(s): ref.'],
]);
