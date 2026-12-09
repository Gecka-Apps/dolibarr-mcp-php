<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\GetProductPurchasePrices;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire']);
});

it('returns the supplier prices without the product properties they carry', function () {
    $prices = $this->dolibarrFixture('product/purchase-prices');
    $this->dolibarr->respond('GET', 'products/174/purchase_prices', $prices);

    $result = DolibarrServer::tool(GetProductPurchasePrices::class, ['product_id' => 174])->assertOk()->json();

    expect($result['count'])->toBe(count($prices))
        ->and(array_keys($result['items'][0]))->toEqualCanonicalizing(array_values(array_intersect(EntityDefinition::of('purchase_price')->summary(), array_keys($prices[0]))))
        ->and($result['items'][0]['product_fourn_price_id'])->toBe($prices[0]['product_fourn_price_id'])
        ->and($result['items'][0]['fourn_date_creation'])->toMatch('/^\d{4}-\d{2}-\d{2}T/')
        ->and($result['items'][0])->not->toHaveKeys(['id', 'label', 'array_options']);
});

it('returns an empty list for a product without supplier price', function () {
    $this->dolibarr->respond('GET', 'products/174/purchase_prices', []);

    DolibarrServer::tool(GetProductPurchasePrices::class, ['product_id' => 174])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('reports a product that does not exist', function () {
    $this->dolibarr->respond('GET', 'products/999/purchase_prices', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(GetProductPurchasePrices::class, ['product_id' => 999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Product not found']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProductPurchasePrices::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'unknown argument' => [['product_id' => 1, 'supplier_id' => 2], 'Unknown argument(s): supplier_id.'],
]);
