<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Products\GetProductPurchasePrices;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('returns the supplier prices of a product without the product properties', function () {
    $priced = array_keys($this->raw->get('products/purchase_prices', ['limit' => 1]));

    if ($priced === []) {
        $this->markTestSkipped('No product has a purchase price.');
    }

    $raw = $this->raw->get("products/{$priced[0]}/purchase_prices");
    $result = $this->callTool(GetProductPurchasePrices::class, ['product_id' => (int) $priced[0]])->assertOk()->json();

    expect($result['count'])->toBe(count($raw))
        ->and(array_column($result['items'], 'product_fourn_price_id'))->toBe(array_column($raw, 'product_fourn_price_id'));

    foreach ($result['items'] as $price) {
        expect(array_diff(array_keys($price), EntityDefinition::of('purchase_price')->summary()))->toBe([])
            ->and($price)->toHaveKeys(['product_fourn_price_id', 'fourn_id', 'fourn_price', 'fourn_qty']);
        $this->assertNoRawTimestamps($price, 'purchase price');
    }
});

it('returns an empty list for a product without supplier price', function () {
    $productId = $this->raw->post('products', ['ref' => 'MCPLIVE-' . strtoupper(bin2hex(random_bytes(4))), 'label' => 'MCP live test products', 'type' => 0]);

    try {
        $this->callTool(GetProductPurchasePrices::class, ['product_id' => $productId])->assertOk()->assertSee('{"count":0,"items":[]}');
    } finally {
        $this->deleteLiveRecords(["products/{$productId}"]);
    }
});

it('reports a product that does not exist', function () {
    $this->callTool(GetProductPurchasePrices::class, ['product_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProductPurchasePrices::class, $arguments, $message);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'reference' => [['product_id' => 'MCPLIVE'], 'product id'],
    'unknown argument' => [['product_id' => 1, 'fields' => 'id'], 'Unknown argument(s): fields.'],
]);
