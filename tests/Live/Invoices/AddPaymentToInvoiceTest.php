<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Invoices\AddPaymentToInvoice;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

// The REST API cannot delete a customer payment, so the tests recording a
// payment leave the paid invoice and its customer behind, named "MCP live
// test invoices": they run only with DOLIBARR_LIVE_PAYMENTS=1. The other
// tests stop before any payment.

beforeEach(function () {
    $this->connectToLiveDolibarr();

    $this->invoiceId = $this->liveDraftInvoice($this->liveCustomer());
    $currency = $this->raw->get("invoices/{$this->invoiceId}")['multicurrency_code'];
    $modes = collect($this->raw->list('setup/dictionary/payment_types', ['limit' => 100]))->keyBy('code');
    $account = collect($this->raw->list('bankaccounts', ['limit' => 100, 'sqlfilters' => '(t.clos:=:0)']))
        ->first(fn(array $account): bool => $account['type'] === '1' && $account['currency_code'] === $currency);

    if (! isset($modes['VIR'], $modes['CHQ']) || $account === null) {
        $this->markTestSkipped('The instance lacks the transfer or cheque payment mode, or an open current account in the invoice currency.');
    }

    $this->transferId = (int) $modes['VIR']['id'];
    $this->chequeId = (int) $modes['CHQ']['id'];
    $this->accountId = (int) $account['id'];
    $this->payments = fn(): array => $this->raw->list("invoices/{$this->invoiceId}/payments");
    $this->payment = ['invoice_id' => $this->invoiceId, 'date' => '2026-12-02', 'payment_mode_id' => $this->transferId, 'account_id' => $this->accountId];
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('refuses a draft invoice', function () {
    $this->callTool(AddPaymentToInvoice::class, $this->payment)->assertHasErrors(['is draft: only unpaid invoices can be paid.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an unknown payment mode and a cheque without issuer, recording nothing', function () {
    $this->liveValidate($this->invoiceId);

    $this->callTool(AddPaymentToInvoice::class, [...$this->payment, 'payment_mode_id' => 999999])
        ->assertHasErrors(['No active payment mode for customer payments has the id 999999.']);
    $this->callTool(AddPaymentToInvoice::class, [...$this->payment, 'payment_mode_id' => $this->chequeId])
        ->assertHasErrors(['A cheque payment needs the name of its issuer.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET'])
        ->and(($this->payments)())->toBe([]);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(AddPaymentToInvoice::class, [...$this->payment, 'invoice_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(AddPaymentToInvoice::class, [...$this->payment, ...$arguments], $message);
})->with([
    'no bank account' => [['account_id' => null], 'account id'],
    'no payment mode' => [['payment_mode_id' => null], 'payment mode id'],
    'mode code' => [['payment_mode_id' => 'VIR'], 'payment mode id'],
    'no date' => [['date' => null], 'date'],
    'date as timestamp' => [['date' => 1796130000], 'date'],
    'impossible date' => [['date' => '2026-02-30'], 'date'],
    'amount' => [['amount' => 10], 'Unknown argument(s): amount.'],
    'reference too long' => [['num_payment' => str_repeat('9', 51)], 'num payment'],
    'close flag as text' => [['close_paid' => 'yes'], 'close paid'],
]);

it('records a transfer of the remaining amount and classifies the invoice as paid', function () {
    $this->liveValidate($this->invoiceId);
    $due = $this->raw->get("invoices/{$this->invoiceId}")['remaintopay'];

    $result = $this->callTool(AddPaymentToInvoice::class, [...$this->payment, 'num_payment' => 'MCP-LIVE-VIR'])->assertOk()->json();
    $invoice = $this->raw->get("invoices/{$this->invoiceId}");
    $payments = ($this->payments)();

    fwrite(STDERR, "Live suite: payment {$result['payment_id']} recorded on invoice {$this->invoiceId}\n");

    expect($result)->toMatchArray(['invoice_id' => $this->invoiceId, 'amount' => $due])
        ->and($result['payment_id'])->toBeInt()
        ->and($invoice)->toMatchArray(['status' => '2', 'paye' => '1'])
        ->and((float) $invoice['remaintopay'])->toBe(0.0)
        ->and($payments)->toHaveCount(1)
        ->and((float) $payments[0]['amount'])->toBe((float) $due)
        ->and($payments[0]['num'])->toBe('MCP-LIVE-VIR');
})->skip(fn(): bool => env('DOLIBARR_LIVE_PAYMENTS') !== '1', 'Set DOLIBARR_LIVE_PAYMENTS=1 to record payments that the API cannot delete.');

it('records a cheque with its issuer and leaves the invoice open when asked', function () {
    $this->liveValidate($this->invoiceId);

    $result = $this->callTool(AddPaymentToInvoice::class, [
        ...$this->payment,
        'payment_mode_id' => $this->chequeId,
        'cheque_issuer' => 'MCP live test issuer',
        'cheque_bank' => 'MCP live test bank',
        'close_paid' => false,
    ])->assertOk()->json();

    fwrite(STDERR, "Live suite: payment {$result['payment_id']} recorded on invoice {$this->invoiceId}\n");

    expect($this->raw->get("invoices/{$this->invoiceId}"))->toMatchArray(['status' => '1', 'paye' => '0'])
        ->and(($this->payments)())->toHaveCount(1);
})->skip(fn(): bool => env('DOLIBARR_LIVE_PAYMENTS') !== '1', 'Set DOLIBARR_LIVE_PAYMENTS=1 to record payments that the API cannot delete.');

it('reports a bank account that does not exist, recording no payment', function () {
    $this->liveValidate($this->invoiceId);

    $this->callTool(AddPaymentToInvoice::class, [...$this->payment, 'account_id' => 999999])->assertHasErrors(['Dolibarr refused the request']);

    expect(($this->payments)())->toBe([])
        ->and($this->raw->get("invoices/{$this->invoiceId}")['status'])->toBe('1');
})->skip(fn(): bool => env('DOLIBARR_LIVE_PAYMENTS') !== '1', 'Set DOLIBARR_LIVE_PAYMENTS=1 to record payments that the API cannot delete.');
