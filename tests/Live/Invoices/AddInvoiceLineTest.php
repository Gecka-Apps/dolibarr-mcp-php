<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Invoices\AddInvoiceLine;
use App\Mcp\Tools\Invoices\CreateInvoice;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->customerId = $this->liveCustomer();
    $this->line = ['desc' => 'MCP live test added', 'qty' => 3, 'subprice' => 200, 'tva_tx' => 11, 'product_type' => 1];

    // Descriptions of the lines of an invoice, in the order Dolibarr shows them.
    $this->descriptions = fn(int $id): array => array_column($this->raw->get("invoices/{$id}")['lines'], 'desc');
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('adds the line after those of an invoice created by create_invoice', function () {
    $created = $this->callTool(CreateInvoice::class, ['socid' => $this->customerId, 'lines' => [
        ['desc' => 'MCP live test first', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1],
        ['desc' => 'MCP live test second', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1],
    ]])->assertOk()->json();
    $id = $this->trackInvoice($created['id']);

    $result = $this->callTool(AddInvoiceLine::class, ['invoice_id' => $id, ...$this->line])->assertOk()->json();
    $stored = $this->raw->get("invoices/{$id}");

    expect($result['line_id'])->toBeInt()
        ->and(array_column($stored['lines'], 'desc'))->toBe(['MCP live test first', 'MCP live test second', 'MCP live test added'])
        ->and(array_column($stored['lines'], 'id')[2])->toBe((string) $result['line_id'])
        ->and((float) $stored['total_ht'])->toBe(800.0);
});

it('adds the line last on an invoice whose lines sit at rank 0', function () {
    $id = $this->trackInvoice((int) $this->raw->post('invoices', ['socid' => $this->customerId, 'lines' => [
        ['desc' => 'MCP live test first', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1],
        ['desc' => 'MCP live test second', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1],
    ]]));

    $this->callTool(AddInvoiceLine::class, ['invoice_id' => $id, ...$this->line])->assertOk();
    $this->callTool(AddInvoiceLine::class, ['invoice_id' => $id, ...$this->line, 'desc' => 'MCP live test added again'])->assertOk();

    expect(($this->descriptions)($id))->toBe(['MCP live test first', 'MCP live test second', 'MCP live test added', 'MCP live test added again']);
});

it('adds a product line typed by its product, with or without a description', function (bool $described) {
    $product = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id,type'])[0] ?? null;

    if ($product === null) {
        $this->markTestSkipped('The instance has no product.');
    }

    $line = array_diff_key($this->line, array_flip($described ? ['product_type'] : ['product_type', 'desc']));
    $id = $this->liveDraftInvoice($this->customerId);
    $this->callTool(AddInvoiceLine::class, ['invoice_id' => $id, ...$line, 'product_id' => (int) $product['id']])->assertOk();

    $lines = $this->raw->get("invoices/{$id}")['lines'];
    $stored = end($lines);

    expect($stored)->toMatchArray(['fk_product' => $product['id'], 'product_type' => $product['type'], 'desc' => $described ? 'MCP live test added' : '']);
})->with(['with a description' => true, 'without a description' => false]);

it('adds a line with a discount', function () {
    $id = $this->liveDraftInvoice($this->customerId);
    $result = $this->callTool(AddInvoiceLine::class, ['invoice_id' => $id, ...$this->line, 'remise_percent' => 25])->assertOk()->json();

    $line = collect($this->raw->get("invoices/{$id}")['lines'])->firstWhere('id', (string) $result['line_id']);

    expect((float) $line['remise_percent'])->toBe(25.0)
        ->and((float) $line['total_ht'])->toBe(450.0);
});

it('refuses a validated invoice without adding anything', function () {
    $id = $this->liveDraftInvoice($this->customerId);
    $this->liveValidate($id);

    $this->callTool(AddInvoiceLine::class, ['invoice_id' => $id, ...$this->line])->assertHasErrors(['is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and(($this->descriptions)($id))->toHaveCount(2);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(AddInvoiceLine::class, ['invoice_id' => 999999999, ...$this->line])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid lines before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(AddInvoiceLine::class, ['invoice_id' => 1, ...$this->line, ...$arguments], $message);
})->with([
    'type given as null' => [['product_type' => null], 'product type'],
    'type outside the list' => [['product_type' => 2], 'The product_type argument must be one of: 0, 1.'],
    'product line with a type' => [['product_id' => 1], 'product_type is taken from the product: do not give it with product_id.'],
    'discount above 100' => [['remise_percent' => 101], 'remise percent'],
    'negative discount' => [['remise_percent' => -1], 'remise percent'],
    'empty description' => [['desc' => ''], 'desc'],
    'quantity as text' => [['qty' => 'three'], 'qty'],
    'VAT rate above 100' => [['tva_tx' => 101], 'tva tx'],
    'VAT rate with its code' => [['tva_tx' => '11 (TGC)'], 'tva tx'],
    'product as reference' => [['product_id' => 'ROUTER'], 'product id'],
    'rank' => [['rang' => 1], 'Unknown argument(s): rang.'],
]);

it('refuses a free line without its type or its description before calling Dolibarr', function (string $missing, string $message) {
    $line = $this->line;
    unset($line[$missing]);

    $this->assertRefusedLocally(AddInvoiceLine::class, ['invoice_id' => 1, ...$line], $message);
})->with([
    'no type' => ['product_type', 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
    'no description' => ['desc', 'A free line needs a description: give desc, or product_id for a product of the catalogue.'],
]);
