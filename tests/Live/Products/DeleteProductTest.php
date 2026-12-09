<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Products\DeleteProduct;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->ref = 'MCPLIVE-' . strtoupper(bin2hex(random_bytes(4)));
    $this->productId = $this->raw->post('products', ['ref' => $this->ref, 'label' => 'MCP live test products', 'type' => 0]);
    $this->cleanup = [];
});

// Whatever a test leaves behind is removed in reverse order of creation,
// every deletion attempted even when one fails.
afterEach(function () {
    $paths = array_reverse($this->cleanup ?? []);

    if (isset($this->productId)) {
        try {
            $this->raw->get("products/{$this->productId}");
            $paths[] = "products/{$this->productId}";
        } catch (DolibarrApiException $e) {
            expect($e->status)->toBe(404);
            fwrite(STDERR, "Live suite: created products/{$this->productId}, deleted by the tool\n");
        }
    }

    $this->deleteLiveRecords($paths);
});

it('deletes the product and names it', function () {
    $this->callTool(DeleteProduct::class, ['product_id' => $this->productId])
        ->assertOk()
        ->assertSee(json_encode(['deleted' => ['id' => $this->productId, 'ref' => $this->ref, 'label' => 'MCP live test products']]));

    expect(fn() => $this->raw->get("products/{$this->productId}"))->toThrow(DolibarrApiException::class);
});

it('keeps a product used in an invoice', function () {
    $customer = $this->raw->post('thirdparties', ['name' => 'MCP live test products', 'client' => 1, 'code_client' => '-1']);
    $this->cleanup[] = "thirdparties/{$customer}";
    $invoice = $this->raw->post('invoices', [
        'socid' => $customer,
        'type' => 0,
        'date' => time(),
        'lines' => [['fk_product' => $this->productId, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0, 'desc' => 'MCP live test products']],
    ]);
    $this->cleanup[] = "invoices/{$invoice}";

    $this->callTool(DeleteProduct::class, ['product_id' => $this->productId])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 409)']);

    expect($this->raw->get("products/{$this->productId}")['ref'])->toBe($this->ref);
});

it('reports a product that does not exist, deleting nothing', function () {
    $this->callTool(DeleteProduct::class, ['product_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteProduct::class, $arguments, $message);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'negative' => [['product_id' => -1], 'product id'],
    'reference' => [['product_id' => 'MCPLIVE'], 'product id'],
    'list' => [['product_id' => [1, 2]], 'product id'],
    'unknown argument' => [['product_id' => 1, 'force' => true], 'Unknown argument(s): force.'],
]);
