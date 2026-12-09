<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\SetInvoiceProject;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['facture.creer', 'projet.lire']);
    $this->invoice = $this->dolibarrFixture('invoice/detail');
    $this->dolibarr->respond('GET', 'invoices/36511', $this->invoice);
    $this->dolibarr->respond('PUT', 'invoices/36511', [...$this->invoice, 'fk_project' => '6']);
});

it('links the invoice to a project of its customer or of no third party', function (?string $owner) {
    $this->dolibarr->respond('GET', 'projects/6', ['id' => '6', 'ref' => 'PJ2612-0002', 'socid' => $owner]);

    $invoice = DolibarrServer::tool(SetInvoiceProject::class, ['invoice_id' => 36511, 'project_id' => 6])->assertOk()->json();

    expect($invoice)->toEqual(['id' => '36511', 'ref' => 'REF-0005', 'socid' => '59', 'fk_project' => '6'])
        ->and($this->dolibarr->calls)->toBe([
            ['method' => 'GET', 'path' => 'invoices/36511', 'data' => []],
            ['method' => 'GET', 'path' => 'projects/6', 'data' => []],
            ['method' => 'PUT', 'path' => 'invoices/36511', 'data' => ['fk_project' => 6]],
        ]);
})->with(['same customer' => '59', 'no third party' => null, 'third party zero' => '0', 'empty third party' => '']);

it('refuses a project of another third party', function () {
    $this->dolibarr->respond('GET', 'projects/6', ['id' => '6', 'ref' => 'PJ2612-0002', 'socid' => '1']);

    DolibarrServer::tool(SetInvoiceProject::class, ['invoice_id' => 36511, 'project_id' => 6])
        ->assertHasErrors(['Project PJ2612-0002 belongs to another third party than the customer of invoice REF-0005.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('reports a project Dolibarr does not show', function () {
    $this->dolibarr->respond('GET', 'projects/7', new DolibarrApiException('Not Found: Project not found', 404));

    DolibarrServer::tool(SetInvoiceProject::class, ['invoice_id' => 36511, 'project_id' => 7])->assertHasErrors(['HTTP 404']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SetInvoiceProject::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no project' => [['invoice_id' => 36511], 'project id'],
    'project zero to unlink' => [['invoice_id' => 36511, 'project_id' => 0], 'project id'],
    'project reference' => [['invoice_id' => 36511, 'project_id' => 'PJ2612-0002'], 'project id'],
]);
