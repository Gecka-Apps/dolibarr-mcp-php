<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\UpdateInvoice;
use Carbon\CarbonImmutable;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['facture.creer']);
    $this->draft = $this->dolibarrFixture('invoice/draft');
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);
    $this->dolibarr->respond('PUT', 'invoices/37062', $this->draft);
});

it('sends the new dates of a draft as midnight in the server zone and returns the invoice', function () {
    $invoice = DolibarrServer::tool(UpdateInvoice::class, ['invoice_id' => 37062, 'date' => '2026-12-05', 'due_date' => '2027-01-04'])
        ->assertOk()
        ->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'invoices/37062', 'data' => []],
        ['method' => 'PUT', 'path' => 'invoices/37062', 'data' => [
            'date' => CarbonImmutable::parse('2026-12-05', 'Pacific/Noumea')->getTimestamp(),
            'date_lim_reglement' => CarbonImmutable::parse('2027-01-04', 'Pacific/Noumea')->getTimestamp(),
        ]],
    ])
        ->and(array_keys($invoice))->toEqualCanonicalizing(EntityDefinition::of('invoice')->standard())
        ->and($invoice)->toMatchArray(['id' => '37062', 'date' => '2026-12-02']);
});

it('changes the due date alone when it still follows the invoice date', function () {
    DolibarrServer::tool(UpdateInvoice::class, ['invoice_id' => 37062, 'due_date' => '2026-12-02'])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['date_lim_reglement' => 1796130000]);
});

it('refuses dates that put the due date before the invoice date', function (array $dates) {
    DolibarrServer::tool(UpdateInvoice::class, ['invoice_id' => 37062, ...$dates])
        ->assertHasErrors(['The due date cannot be before the invoice date.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([
    'new due date before the current date' => [['due_date' => '2026-12-01']],
    'new date after the current due date' => [['date' => '2026-12-03']],
    'both given in the wrong order' => [['date' => '2026-12-20', 'due_date' => '2026-12-10']],
]);

it('refuses an invoice that is not a draft', function () {
    $this->dolibarr->respond('GET', 'invoices/36511', $this->dolibarrFixture('invoice/detail'));

    DolibarrServer::tool(UpdateInvoice::class, ['invoice_id' => 36511, 'due_date' => '2027-01-01'])
        ->assertHasErrors(['Invoice REF-0005 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses a call that changes nothing, and invalid arguments, before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateInvoice::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no change' => [['invoice_id' => 37062], 'Nothing to change: give at least one of date, due_date.'],
    'no invoice' => [['date' => '2026-12-01'], 'invoice id'],
    'date in another format' => [['invoice_id' => 37062, 'date' => '2026/12/01'], 'date'],
    'Python due date name for the column' => [['invoice_id' => 37062, 'date_lim_reglement' => '2026-12-01'], 'Unknown argument(s): date_lim_reglement.'],
]);
