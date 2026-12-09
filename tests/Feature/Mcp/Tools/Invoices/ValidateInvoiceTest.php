<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\ValidateInvoice;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['facture.creer']);
    $this->dolibarr->respond('GET', 'invoices/37062', $this->dolibarrFixture('invoice/draft'));
    $this->dolibarr->respond('POST', 'invoices/37062/validate', $this->dolibarrFixture('invoice/detail'));
});

it('validates a draft and returns the numbered invoice without its payment link', function () {
    $invoice = DolibarrServer::tool(ValidateInvoice::class, ['invoice_id' => 37062])->assertOk()->json();

    expect($this->dolibarr->calls[1])->toBe(['method' => 'POST', 'path' => 'invoices/37062/validate', 'data' => []])
        ->and(array_keys($invoice))->toEqualCanonicalizing(EntityDefinition::of('invoice')->standard())
        ->and($invoice)->toMatchArray(['ref' => 'REF-0005', 'status' => '1']);
});

it('passes the warehouse the products leave', function () {
    DolibarrServer::tool(ValidateInvoice::class, ['invoice_id' => 37062, 'warehouse_id' => 2])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe(['idwarehouse' => 2]);
});

it('refuses an invoice that is not a draft', function (string $status, string $name) {
    $this->dolibarr->respond('GET', 'invoices/36511', [...$this->dolibarrFixture('invoice/detail'), 'status' => $status]);

    DolibarrServer::tool(ValidateInvoice::class, ['invoice_id' => 36511])
        ->assertHasErrors(["Invoice REF-0005 is {$name}: only draft invoices can be validated."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([['1', 'unpaid'], ['2', 'paid'], ['3', 'cancelled']]);

it('reports a refusal of Dolibarr', function () {
    $this->dolibarr->respond('POST', 'invoices/37062/validate', new DolibarrApiException('Internal Server Error: Error when validating Invoice: ErrorObjectMustHaveLinesToBeValidated', 500));

    DolibarrServer::tool(ValidateInvoice::class, ['invoice_id' => 37062])->assertHasErrors(['ErrorObjectMustHaveLinesToBeValidated']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(ValidateInvoice::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no invoice' => [[], 'invoice id'],
    'warehouse zero' => [['invoice_id' => 37062, 'warehouse_id' => 0], 'warehouse id'],
    'trigger option' => [['invoice_id' => 37062, 'notrigger' => 1], 'Unknown argument(s): notrigger.'],
    'forced number' => [['invoice_id' => 37062, 'force_number' => 'FA001'], 'Unknown argument(s): force_number.'],
]);
