<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\GetProductById;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->productId = (int) $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id'])[0]['id'];
});

it('returns every field of the product in one call, dates formatted', function () {
    $raw = $this->raw->get("products/{$this->productId}");
    $product = $this->callTool(GetProductById::class, ['product_id' => $this->productId])->assertOk()->json();

    expect($product['id'])->toBe((string) $this->productId)
        ->and(array_keys($product))->toEqualCanonicalizing(array_keys($raw))
        ->and($this->dolibarr->calls)->toHaveCount(1);

    if (is_numeric($raw['date_creation'] ?? null)) {
        expect(strtotime($product['date_creation']))->toBe((int) $raw['date_creation']);
    }

    $this->assertNoRawTimestamps($product, 'product');
});

it('keeps only the requested fields, empty ones included', function () {
    $raw = $this->raw->get("products/{$this->productId}");
    $empty = array_keys(array_filter($raw, fn(mixed $value): bool => $value === null));

    $product = $this->callTool(GetProductById::class, ['product_id' => $this->productId, 'fields' => 'id,ref,' . implode(',', $empty)])->assertOk()->json();

    expect(array_keys($product))->toEqualCanonicalizing(['id', 'ref', ...$empty]);
});

it('refuses the fields the product does not have', function () {
    $this->callTool(GetProductById::class, ['product_id' => $this->productId, 'fields' => 'id,bogus,lable'])
        ->assertHasErrors(['Unknown field(s): bogus, lable.']);
});

it('reports a product that does not exist', function (int $id) {
    $this->callTool(GetProductById::class, ['product_id' => $id])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
})->with([999999999, PHP_INT_MAX]);

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProductById::class, $arguments, $message);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'negative' => [['product_id' => -1], 'product id'],
    'fractional' => [['product_id' => 1.5], 'product id'],
    'reference' => [['product_id' => 'SKU-0042'], 'product id'],
    'unknown argument' => [['product_id' => 1, 'includestockdata' => 1], 'Unknown argument(s): includestockdata.'],
]);
