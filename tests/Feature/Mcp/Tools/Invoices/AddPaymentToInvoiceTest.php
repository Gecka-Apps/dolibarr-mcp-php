<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\AddPaymentToInvoice;
use Carbon\CarbonImmutable;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->user = $this->mcpUser(['can_write' => true]);
    $this->actAsMcpUser($this->user, ['facture.lire', 'facture.creer']);
    $this->invoice = $this->dolibarrFixture('invoice/detail');
    $this->modes = $this->dolibarrFixture('payment_mode/list');
    $this->dolibarr->respond('GET', 'invoices/36511', $this->invoice);
    $this->dolibarr->respond('GET', 'setup/dictionary/payment_types', $this->modes);
    $this->dolibarr->respond('POST', 'invoices/36511/payments', 812);
    $this->transfer = ['invoice_id' => 36511, 'date' => '2026-12-02', 'payment_mode_id' => 2, 'account_id' => 1];
});

it('takes the payment right of the Dolibarr version', function (string $version, string $right) {
    $this->actAsMcpUser($this->user, [], new DolibarrVersion($version));

    expect(app(AddPaymentToInvoice::class)->requiredRights())->toBe(['facture.lire', $right]);
})->with([
    '22' => ['22.0.5', 'facture.creer'],
    '23' => ['23.0.3', 'facture.creer'],
    '24' => ['24.0.0', 'facture.paiement'],
]);

it('records the payment of the remaining amount and returns it', function () {
    DolibarrServer::tool(AddPaymentToInvoice::class, $this->transfer)
        ->assertOk()
        ->assertSee('{"payment_id":812,"invoice_id":36511,"amount":"785"}');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'invoices/36511', 'data' => []],
        ['method' => 'GET', 'path' => 'setup/dictionary/payment_types', 'data' => ['limit' => 100]],
        ['method' => 'POST', 'path' => 'invoices/36511/payments', 'data' => [
            'datepaye' => CarbonImmutable::parse('2026-12-02', 'Pacific/Noumea')->getTimestamp(),
            'paymentid' => 2,
            'closepaidinvoices' => 'yes',
            'accountid' => 1,
        ]],
    ]);
});

it('passes the reference and the cheque details, and can leave the invoice open', function () {
    DolibarrServer::tool(AddPaymentToInvoice::class, [
        ...$this->transfer,
        'payment_mode_id' => 7,
        'num_payment' => '0012345',
        'cheque_issuer' => 'Acme SARL',
        'cheque_bank' => 'BCI',
        'close_paid' => false,
    ])->assertOk();

    expect($this->dolibarr->calls[2]['data'])->toMatchArray([
        'paymentid' => 7,
        'closepaidinvoices' => 'no',
        'num_payment' => '0012345',
        'chqemetteur' => 'Acme SARL',
        'chqbank' => 'BCI',
    ]);
});

it('refuses a cheque without its issuer', function () {
    DolibarrServer::tool(AddPaymentToInvoice::class, [...$this->transfer, 'payment_mode_id' => 7])
        ->assertHasErrors(['A cheque payment needs the name of its issuer.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('refuses a payment mode that is not an active mode for customers', function (int $mode) {
    $this->modes[] = ['id' => '60', 'code' => 'LCR', 'type' => '1', 'label' => 'Supplier only', 'module' => null];
    $this->dolibarr->respond('GET', 'setup/dictionary/payment_types', $this->modes);

    DolibarrServer::tool(AddPaymentToInvoice::class, [...$this->transfer, 'payment_mode_id' => $mode])
        ->assertHasErrors(["No active payment mode for customer payments has the id {$mode}."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
})->with(['unknown' => 999, 'supplier only' => 60]);

it('refuses an invoice that is not validated and unpaid', function (string $status, string $name) {
    $this->dolibarr->respond('GET', 'invoices/36511', [...$this->invoice, 'status' => $status]);

    DolibarrServer::tool(AddPaymentToInvoice::class, $this->transfer)
        ->assertHasErrors(["Invoice REF-0005 is {$name}: only unpaid invoices can be paid."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['0', 'draft'], ['2', 'paid'], ['3', 'cancelled']]);

it('refuses an invoice with nothing left to pay', function (mixed $remaining) {
    $this->dolibarr->respond('GET', 'invoices/36511', [...$this->invoice, 'remaintopay' => $remaining]);

    DolibarrServer::tool(AddPaymentToInvoice::class, $this->transfer)->assertHasErrors(['Invoice REF-0005 has nothing left to pay.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['zero' => '0', 'zero amount' => '0.00', 'missing' => null]);

it('pays the negative remaining amount of a credit note', function () {
    $this->dolibarr->respond('GET', 'invoices/36511', [...$this->invoice, 'type' => '2', 'remaintopay' => '-150']);

    DolibarrServer::tool(AddPaymentToInvoice::class, $this->transfer)->assertOk()->assertSee('"amount":"-150"');
});

it('requires the bank account, the payment mode and the date', function (string $missing) {
    $arguments = $this->transfer;
    unset($arguments[$missing]);

    DolibarrServer::tool(AddPaymentToInvoice::class, $arguments)->assertHasErrors([str_replace('_', ' ', $missing)]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['invoice_id', 'date', 'payment_mode_id', 'account_id']);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddPaymentToInvoice::class, [...$this->transfer, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'date in another format' => [['date' => '02/12/2026'], 'date'],
    'mode code instead of id' => [['payment_mode_id' => 'VIR'], 'payment mode id'],
    'account zero' => [['account_id' => 0], 'account id'],
    'reference longer than its column' => [['num_payment' => str_repeat('1', 51)], 'num payment'],
    'amount' => [['amount' => 100], 'Unknown argument(s): amount.'],
    'close flag as text' => [['close_paid' => 'maybe'], 'close paid'],
]);

it('reports a refusal of Dolibarr', function () {
    $this->dolibarr->respond('POST', 'invoices/36511/payments', new DolibarrApiException('Bad Request: Add payment to bank error : ', 400));

    DolibarrServer::tool(AddPaymentToInvoice::class, $this->transfer)->assertHasErrors(['Dolibarr refused the request (HTTP 400): Bad Request: Add payment to bank error']);
});
