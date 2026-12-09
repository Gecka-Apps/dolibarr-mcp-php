<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\DeleteProductPurchasePrice;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    $supplierId = (int) ($this->raw->list('thirdparties', ['limit' => 1, 'mode' => 4, 'properties' => 'id'])[0]['id'] ?? 0);

    if ($supplierId === 0) {
        $this->markTestSkipped('The instance has no supplier.');
    }

    // Two test products, each with one supplier price.
    $this->products = [];
    $this->prices = [];

    foreach (['A', 'B'] as $name) {
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $productId = $this->raw->post('products', ['ref' => "MCPLIVE-{$name}-{$suffix}", 'label' => 'MCP live test products', 'type' => 0]);
        $this->products[$name] = $productId;
        $this->prices[$name] = $this->raw->post("products/{$productId}/purchase_prices", [
            'qty' => 1, 'buyprice' => 100, 'price_base_type' => 'HT', 'fourn_id' => $supplierId, 'availability' => 0,
            'ref_fourn' => "MCPLIVE-SUP-{$suffix}", 'tva_tx' => 0, 'multicurrency_buyprice' => 100, 'multicurrency_tx' => 1,
        ]);
    }
});

afterEach(function () {
    $this->deleteLiveRecords(array_map(fn(int $id): string => "products/{$id}", array_values($this->products ?? [])));
});

it('deletes a price of the product and returns it', function () {
    $result = $this->callTool(DeleteProductPurchasePrice::class, ['product_id' => $this->products['A'], 'price_id' => $this->prices['A']])->assertOk()->json();

    expect((int) $result['deleted']['product_fourn_price_id'])->toBe($this->prices['A'])
        ->and($this->raw->get("products/{$this->products['A']}/purchase_prices"))->toBe([])
        ->and($this->raw->get("products/{$this->products['B']}/purchase_prices"))->toHaveCount(1);
});

it('refuses the price of another product, which Dolibarr would delete, and keeps it', function () {
    $this->callTool(DeleteProductPurchasePrice::class, ['product_id' => $this->products['A'], 'price_id' => $this->prices['B']])
        ->assertHasErrors(["Product {$this->products['A']} has no purchase price {$this->prices['B']}."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and((int) $this->raw->get("products/{$this->products['B']}/purchase_prices")[0]['product_fourn_price_id'])->toBe($this->prices['B']);
});

it('refuses a price that does not exist', function () {
    $this->callTool(DeleteProductPurchasePrice::class, ['product_id' => $this->products['A'], 'price_id' => 999999999])
        ->assertHasErrors(["Product {$this->products['A']} has no purchase price 999999999."]);
});

it('reports a product that does not exist', function () {
    $this->callTool(DeleteProductPurchasePrice::class, ['product_id' => 999999999, 'price_id' => $this->prices['A']])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect($this->raw->get("products/{$this->products['A']}/purchase_prices"))->toHaveCount(1);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteProductPurchasePrice::class, $arguments, $message);
})->with([
    'missing price' => [['product_id' => 1], 'price id'],
    'missing product' => [['price_id' => 1], 'product id'],
    'zero price' => [['product_id' => 1, 'price_id' => 0], 'price id'],
    'price as text' => [['product_id' => 1, 'price_id' => 'all'], 'price id'],
    'unknown argument' => [['product_id' => 1, 'price_id' => 1, 'supplier_id' => 2], 'Unknown argument(s): supplier_id.'],
]);
