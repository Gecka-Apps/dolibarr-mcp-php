<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\UpdateProduct;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->productId = $this->raw->post('products', [
        'ref' => 'MCPLIVE-' . strtoupper(bin2hex(random_bytes(4))),
        'label' => 'MCP live test products',
        'type' => 0,
        'price' => 10,
        'price_base_type' => 'HT',
    ]);
});

afterEach(function () {
    $this->deleteLiveRecords(isset($this->productId) ? ["products/{$this->productId}"] : []);
});

it('updates the label, description and statuses and returns the stored product', function () {
    $product = $this->callTool(UpdateProduct::class, [
        'product_id' => $this->productId,
        'label' => 'MCP live test products updated',
        'description' => 'Updated by the live suite',
        'status' => 1,
        'status_buy' => 1,
    ])->assertOk()->json();

    $stored = $this->raw->get("products/{$this->productId}");

    expect($stored)->toMatchArray([
        'label' => 'MCP live test products updated',
        'description' => 'Updated by the live suite',
        'status' => '1',
        'status_buy' => '1',
    ])
        ->and($product['label'])->toBe('MCP live test products updated')
        ->and($product['status'])->toBe('1');
    $this->assertNoRawTimestamps($product, 'product');
});

it('changes only the given field', function () {
    $this->callTool(UpdateProduct::class, ['product_id' => $this->productId, 'status_buy' => 1])->assertOk();

    expect($this->raw->get("products/{$this->productId}"))->toMatchArray(['label' => 'MCP live test products', 'status' => '0', 'status_buy' => '1']);
});

it('changes the price, or says Dolibarr kept it and saved the rest', function () {
    $response = $this->callTool(UpdateProduct::class, ['product_id' => $this->productId, 'price' => 12, 'label' => 'MCP live test products priced']);
    $stored = $this->raw->get("products/{$this->productId}");

    expect($stored['label'])->toBe('MCP live test products priced');

    if ((float) $stored['price'] === 12.0) {
        $response->assertOk();
        fwrite(STDERR, "Live suite: the instance applies prices through the API\n");
    } else {
        expect((float) $stored['price'])->toBe(10.0);
        $response->assertHasErrors(["Dolibarr kept the price of product {$this->productId} at 10.00000000 excluding tax and saved label"]);
    }
});

it('reports a product that does not exist', function () {
    $this->callTool(UpdateProduct::class, ['product_id' => 999999999, 'label' => 'MCP live test products'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateProduct::class, ['product_id' => $this->productId, ...$arguments], $message);
})->with([
    'nothing to update' => [[], 'Nothing to change: give at least one of'],
    'negative price' => [['price' => -1], 'price'],
    'price as text' => [['price' => '12,5'], 'price'],
    'label too long' => [['label' => str_repeat('x', 256)], 'label'],
    'status 2' => [['status' => 2], 'The status argument must be one of: 0, 1.'],
    'stock' => [['stock_reel' => 5], 'Unknown argument(s): stock_reel.'],
    'type' => [['type' => 'service'], 'Unknown argument(s): type.'],
    'VAT rate' => [['tva_tx' => 11], 'Unknown argument(s): tva_tx.'],
]);

it('refuses an invalid product id before calling Dolibarr', function (mixed $id) {
    $this->assertRefusedLocally(UpdateProduct::class, ['product_id' => $id, 'label' => 'x'], 'product id');
})->with([0, -4, 'MCPLIVE']);
