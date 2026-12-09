<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\SetInvoiceProject;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! in_array('set_invoice_project', DolibarrServer::tools()->names(), true)) {
        $this->markTestSkipped('set_invoice_project is not offered: the key cannot read projects, or the projects module is disabled.');
    }

    $this->customerId = $this->liveCustomer();
    $this->invoiceId = $this->liveDraftInvoice($this->customerId);
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('links a draft or validated invoice to a project of its customer, then to another', function () {
    $first = $this->liveProject($this->customerId);
    $second = $this->liveProject(null);

    $result = $this->callTool(SetInvoiceProject::class, ['invoice_id' => $this->invoiceId, 'project_id' => $first])->assertOk()->json();

    expect($result)->toEqual(['id' => (string) $this->invoiceId, 'ref' => $result['ref'], 'socid' => (string) $this->customerId, 'fk_project' => (string) $first])
        ->and($this->raw->get("invoices/{$this->invoiceId}")['fk_project'])->toBe((string) $first);

    $this->liveValidate($this->invoiceId);
    $this->callTool(SetInvoiceProject::class, ['invoice_id' => $this->invoiceId, 'project_id' => $second])->assertOk();

    expect($this->raw->get("invoices/{$this->invoiceId}")['fk_project'])->toBe((string) $second);
});

it('refuses a project of another third party, leaving the invoice unlinked', function () {
    $foreign = $this->liveProject($this->liveCustomer());

    $this->callTool(SetInvoiceProject::class, ['invoice_id' => $this->invoiceId, 'project_id' => $foreign])
        ->assertHasErrors(['belongs to another third party than the customer of invoice']);

    expect($this->raw->get("invoices/{$this->invoiceId}")['fk_project'])->toBeNull()
        ->and(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
});

it('reports a project or an invoice that does not exist', function (string $missing) {
    $project = $this->liveProject($this->customerId);
    $arguments = $missing === 'project'
        ? ['invoice_id' => $this->invoiceId, 'project_id' => 999999999]
        : ['invoice_id' => 999999999, 'project_id' => $project];

    $this->callTool(SetInvoiceProject::class, $arguments)->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->not->toContain('PUT');
})->with(['project', 'invoice']);

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SetInvoiceProject::class, $arguments, $message);
})->with([
    'no project' => [['invoice_id' => 1], 'project id'],
    'project zero' => [['invoice_id' => 1, 'project_id' => 0], 'project id'],
    'project reference' => [['invoice_id' => 1, 'project_id' => 'PJ2612-0001'], 'project id'],
    'no invoice' => [['project_id' => 1], 'invoice id'],
]);
