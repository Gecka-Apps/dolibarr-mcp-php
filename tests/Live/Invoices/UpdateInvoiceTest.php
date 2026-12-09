<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Mcp\Tools\Invoices\UpdateInvoice;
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

it('changes the dates of a draft and returns it', function () {
    $invoice = $this->callTool(UpdateInvoice::class, ['invoice_id' => $this->invoiceId, 'date' => '2026-11-20', 'due_date' => '2026-12-20'])->assertOk()->json();
    $stored = $this->raw->get("invoices/{$this->invoiceId}");
    $dates = app(DolibarrDates::class);

    expect($invoice)->toMatchArray(['id' => (string) $this->invoiceId, 'date' => '2026-11-20', 'date_lim_reglement' => '2026-12-20'])
        ->and($invoice)->not->toHaveKey('online_payment_url')
        ->and($dates->date($stored['date']))->toBe('2026-11-20')
        ->and($dates->date($stored['date_lim_reglement']))->toBe('2026-12-20')
        ->and(count($stored['lines']))->toBe(2);

    $this->assertConfiguredZoneMatches($stored, ['date', 'date_lim_reglement']);
});

it('changes the due date alone', function () {
    $this->callTool(UpdateInvoice::class, ['invoice_id' => $this->invoiceId, 'due_date' => '2099-01-31'])->assertOk();

    expect(app(DolibarrDates::class)->date($this->raw->get("invoices/{$this->invoiceId}")['date_lim_reglement']))->toBe('2099-01-31');
});

it('refuses a due date before the invoice date without changing the invoice', function () {
    $before = $this->raw->get("invoices/{$this->invoiceId}");

    $this->callTool(UpdateInvoice::class, ['invoice_id' => $this->invoiceId, 'date' => '2026-12-20', 'due_date' => '2026-12-19'])
        ->assertHasErrors(['The due date cannot be before the invoice date.']);
    $this->callTool(UpdateInvoice::class, ['invoice_id' => $this->invoiceId, 'due_date' => '2000-01-01'])
        ->assertHasErrors(['The due date cannot be before the invoice date.']);

    $after = $this->raw->get("invoices/{$this->invoiceId}");
    expect([$after['date'], $after['date_lim_reglement']])->toBe([$before['date'], $before['date_lim_reglement']]);
});

it('refuses a validated invoice', function () {
    $this->liveValidate($this->invoiceId);

    $this->callTool(UpdateInvoice::class, ['invoice_id' => $this->invoiceId, 'due_date' => '2099-01-31'])
        ->assertHasErrors(['is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(UpdateInvoice::class, ['invoice_id' => 999999999, 'due_date' => '2099-01-31'])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateInvoice::class, ['invoice_id' => $this->invoiceId, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change: give at least one of date, due_date.'],
    'empty date' => [['date' => ''], 'date'],
    'date with a time' => [['date' => '2026-12-01 10:00'], 'date'],
    'invoice zero' => [['invoice_id' => 0, 'date' => '2026-12-01'], 'invoice id'],
    'note' => [['note_public' => 'Hello'], 'Unknown argument(s): note_public.'],
    'status' => [['status' => 1], 'Unknown argument(s): status.'],
]);
