<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\DeleteProductPurchasePrice;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['produit.lire', 'produit.supprimer']);
    $this->prices = $this->dolibarrFixture('product/purchase-prices');
    $this->priceId = (int) $this->prices[0]['product_fourn_price_id'];
    $this->dolibarr->respond('GET', 'products/174/purchase_prices', $this->prices);
});

it('deletes a price of the product and returns it', function () {
    $this->dolibarr->respond('DELETE', "products/174/purchase_prices/{$this->priceId}", 1);

    $result = DolibarrServer::tool(DeleteProductPurchasePrice::class, ['product_id' => 174, 'price_id' => $this->priceId])->assertOk()->json();

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET products/174/purchase_prices', "DELETE products/174/purchase_prices/{$this->priceId}"])
        ->and($result['deleted']['product_fourn_price_id'])->toBe((string) $this->priceId);
});

it('refuses a price of another product, which Dolibarr would delete', function () {
    DolibarrServer::tool(DeleteProductPurchasePrice::class, ['product_id' => 174, 'price_id' => 49])
        ->assertHasErrors(['Product 174 has no purchase price 49.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('reports a deletion Dolibarr could not do', function () {
    $this->dolibarr->respond('DELETE', "products/174/purchase_prices/{$this->priceId}", -1);

    DolibarrServer::tool(DeleteProductPurchasePrice::class, ['product_id' => 174, 'price_id' => $this->priceId])
        ->assertHasErrors(["Dolibarr could not delete purchase price {$this->priceId}."]);
});

it('reports a product that does not exist', function () {
    $this->dolibarr->respond('GET', 'products/999/purchase_prices', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(DeleteProductPurchasePrice::class, ['product_id' => 999, 'price_id' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Product not found']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(DeleteProductPurchasePrice::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing price' => [['product_id' => 174], 'price id'],
    'missing product' => [['price_id' => 1], 'product id'],
    'zero price' => [['product_id' => 174, 'price_id' => 0], 'price id'],
]);
