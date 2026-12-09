<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Products\GetProductCategories;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->productId = $this->raw->post('products', ['ref' => 'MCPLIVE-' . strtoupper(bin2hex(random_bytes(4))), 'label' => 'MCP live test products', 'type' => 0]);
    $this->categoryId = $this->raw->post('categories', ['label' => 'MCP live test products ' . bin2hex(random_bytes(4)), 'type' => EntityDefinition::of('category')->types()['product']]);
});

afterEach(function () {
    $this->deleteLiveRecords(array_values(array_filter([
        isset($this->categoryId) ? "categories/{$this->categoryId}" : null,
        isset($this->productId) ? "products/{$this->productId}" : null,
    ])));
});

it('returns the categories of the product with their type names', function () {
    $this->raw->post("categories/{$this->categoryId}/objects/product/{$this->productId}");

    $result = $this->callTool(GetProductCategories::class, ['product_id' => $this->productId])->assertOk()->json();

    expect($result['count'])->toBe(1)
        ->and($result['items'][0])->toMatchArray(['id' => (string) $this->categoryId, 'type' => 'product', 'fk_parent' => 0])
        ->and(array_keys($result['items'][0]))->toEqualCanonicalizing(['id', 'label', 'type', 'fk_parent']);
});

it('returns an empty list for a product in no category', function () {
    $this->callTool(GetProductCategories::class, ['product_id' => $this->productId])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('reports a product that does not exist, which Dolibarr answers with an empty list', function () {
    expect($this->raw->list('products/999999999/categories'))->toBe([]);

    $this->callTool(GetProductCategories::class, ['product_id' => 999999999])->assertHasErrors(['Product 999999999 not found.']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProductCategories::class, $arguments, $message);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'reference' => [['product_id' => 'MCPLIVE'], 'product id'],
    'unknown argument' => [['product_id' => 1, 'limit' => 5], 'Unknown argument(s): limit.'],
]);
