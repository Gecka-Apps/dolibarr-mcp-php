<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\DeleteInvoiceLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['facture.creer']);
    $this->draft = $this->dolibarrFixture('invoice/draft');
    $this->dolibarr->respond('GET', 'invoices/37062', $this->draft);
    $remaining = $this->draft;
    $remaining['lines'] = [$this->draft['lines'][1]];
    $remaining['total_ht'] = '1000.00000000';
    $this->dolibarr->respond('DELETE', 'invoices/37062/lines/44169', $remaining);
});

it('deletes the line and returns it with the new totals', function () {
    $result = DolibarrServer::tool(DeleteInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169])->assertOk()->json();

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE'])
        ->and($this->dolibarr->calls[1]['path'])->toBe('invoices/37062/lines/44169')
        ->and($result['deleted_line'])->toMatchArray(['id' => '44169', 'description' => 'Description 1', 'qty' => '2'])
        ->and($result['invoice'])->toMatchArray(['id' => '37062', 'total_ht' => '1000.00000000']);
});

it('refuses a line of another invoice', function () {
    DolibarrServer::tool(DeleteInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 43203])
        ->assertHasErrors(['Invoice REF-0001 has no line 43203.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an invoice that is not a draft', function () {
    $this->dolibarr->respond('GET', 'invoices/36511', $this->dolibarrFixture('invoice/detail'));

    DolibarrServer::tool(DeleteInvoiceLine::class, ['invoice_id' => 36511, 'line_id' => 43203])
        ->assertHasErrors(['Invoice REF-0005 is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports a refusal of Dolibarr', function () {
    $this->dolibarr->respond('DELETE', 'invoices/37062/lines/44169', new DolibarrApiException('Method Not Allowed: ErrorDeleteLineNotAllowedByObjectStatus', 405));

    DolibarrServer::tool(DeleteInvoiceLine::class, ['invoice_id' => 37062, 'line_id' => 44169])->assertHasErrors(['HTTP 405']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(DeleteInvoiceLine::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no line' => [['invoice_id' => 37062], 'line id'],
    'no invoice' => [['line_id' => 44169], 'invoice id'],
    'negative line' => [['invoice_id' => 37062, 'line_id' => -1], 'line id'],
]);
