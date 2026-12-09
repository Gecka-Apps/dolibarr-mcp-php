<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\UpdateProduct;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['produit.creer']);
    $this->product = $this->dolibarrFixture('product/detail');
});

it('sends only the given fields and returns the stored product in the standard tier', function () {
    $this->dolibarr->respond('PUT', 'products/174', [...$this->product, 'label' => 'New label', 'status' => '1']);

    $product = DolibarrServer::tool(UpdateProduct::class, ['product_id' => 174, 'label' => ' New label ', 'status' => 1])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'PUT', 'path' => 'products/174', 'data' => ['label' => 'New label', 'status' => 1]]])
        ->and(array_keys($product))->toEqualCanonicalizing(EntityDefinition::of('product')->standard())
        ->and($product['label'])->toBe('New label');
});

it('sends the price with the base excluding tax and accepts it once stored', function () {
    $this->dolibarr->respond('PUT', 'products/174', [...$this->product, 'price' => '120.00000000']);

    DolibarrServer::tool(UpdateProduct::class, ['product_id' => 174, 'price' => 120])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toBe(['price' => 120.0, 'price_base_type' => 'HT']);
});

it('accepts a price rounded to the decimals of the instance', function (float $requested, string $stored) {
    $this->dolibarr->respond('PUT', 'products/174', [...$this->product, 'price' => $stored]);

    DolibarrServer::tool(UpdateProduct::class, ['product_id' => 174, 'price' => $requested])->assertOk();
})->with([
    'no decimals' => [12.4, '12.00000000'],
    'two decimals' => [12.345, '12.35000000'],
]);

it('reports a price Dolibarr kept, naming what it saved', function () {
    $this->dolibarr->respond('PUT', 'products/174', [...$this->product, 'price' => '10.00000000']);

    DolibarrServer::tool(UpdateProduct::class, ['product_id' => 174, 'price' => 12, 'description' => 'New'])
        ->assertHasErrors(['Dolibarr kept the price of product 174 at 10.00000000 excluding tax and saved description: it changes prices through its API only when the product pricing rule of the instance is explicitly set to one price per product']);
});

it('refuses a call without any field to update', function () {
    DolibarrServer::tool(UpdateProduct::class, ['product_id' => 174])
        ->assertHasErrors(['Nothing to change: give at least one of label, description, price, status, status_buy.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses invalid values before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateProduct::class, ['product_id' => 174, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'negative price' => [['price' => -5], 'price'],
    'price as text' => [['price' => 'ten'], 'price'],
    'label too long' => [['label' => str_repeat('x', 256)], 'label'],
    'status outside the list' => [['status_buy' => 3], 'The status_buy argument must be one of: 0, 1.'],
    'price including tax' => [['price_ttc' => 12], 'Unknown argument(s): price_ttc.'],
    'VAT rate' => [['tva_tx' => 11], 'Unknown argument(s): tva_tx.'],
    'reference' => [['ref' => 'NEW'], 'Unknown argument(s): ref.'],
]);

it('reports a product that does not exist', function () {
    $this->dolibarr->respond('PUT', 'products/999', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(UpdateProduct::class, ['product_id' => 999, 'label' => 'X'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Product not found']);
});
