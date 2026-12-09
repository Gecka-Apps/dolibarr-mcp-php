<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\AddProductPurchasePrice;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    $this->supplierId = (int) ($this->raw->list('thirdparties', ['limit' => 1, 'mode' => 4, 'properties' => 'id'])[0]['id'] ?? 0);
    $this->customerId = (int) ($this->raw->list('thirdparties', ['limit' => 1, 'mode' => 1, 'properties' => 'id', 'sqlfilters' => '(t.fournisseur:=:0)'])[0]['id'] ?? 0);

    if ($this->supplierId === 0) {
        $this->markTestSkipped('The instance has no supplier.');
    }

    $this->productId = $this->raw->post('products', ['ref' => 'MCPLIVE-' . strtoupper(bin2hex(random_bytes(4))), 'label' => 'MCP live test products', 'type' => 0]);
    $this->supplierRef = 'MCPLIVE-SUP-' . strtoupper(bin2hex(random_bytes(4)));
    $this->arguments = ['product_id' => $this->productId, 'fourn_id' => $this->supplierId, 'buyprice' => 1000, 'ref_fourn' => $this->supplierRef, 'tva_tx' => 0];
});

// Deleting the product deletes its supplier prices.
afterEach(function () {
    $this->deleteLiveRecords(isset($this->productId) ? ["products/{$this->productId}"] : []);
});

it('adds a supplier price and returns its id', function () {
    $result = $this->callTool(AddProductPurchasePrice::class, $this->arguments)->assertOk()->json();
    $prices = $this->raw->get("products/{$this->productId}/purchase_prices");

    expect($result['product_fourn_price_id'])->toBeInt()->toBeGreaterThan(0)
        ->and($prices)->toHaveCount(1)
        ->and((int) $prices[0]['product_fourn_price_id'])->toBe($result['product_fourn_price_id'])
        ->and((int) $prices[0]['fourn_id'])->toBe($this->supplierId)
        ->and($prices[0]['fourn_ref'])->toBe($this->supplierRef)
        ->and((float) $prices[0]['fourn_price'])->toBe(1000.0)
        ->and((float) $prices[0]['fourn_qty'])->toBe(1.0);
});

it('adds a price for a quantity, given including tax', function () {
    $this->callTool(AddProductPurchasePrice::class, [...$this->arguments, 'qty' => 10, 'buyprice' => 1110, 'tva_tx' => 11, 'price_base_type' => 'TTC'])->assertOk();
    $price = $this->raw->get("products/{$this->productId}/purchase_prices")[0];

    expect((float) $price['fourn_qty'])->toBe(10.0)
        ->and((float) $price['fourn_price'])->toBe(1000.0)
        ->and((float) $price['fourn_unitprice'])->toBe(100.0)
        ->and((float) $price['fourn_tva_tx'])->toBe(11.0);
});

it('replaces the price of the same supplier, reference and quantity', function () {
    $first = $this->callTool(AddProductPurchasePrice::class, $this->arguments)->json();
    $second = $this->callTool(AddProductPurchasePrice::class, [...$this->arguments, 'buyprice' => 1200])->json();
    $prices = $this->raw->get("products/{$this->productId}/purchase_prices");

    expect($second['product_fourn_price_id'])->toBe($first['product_fourn_price_id'])
        ->and($prices)->toHaveCount(1)
        ->and((float) $prices[0]['fourn_price'])->toBe(1200.0);
});

it('refuses a third party that is not a supplier, adding nothing', function () {
    if ($this->customerId === 0) {
        $this->markTestSkipped('No customer that is not a supplier.');
    }

    $this->callTool(AddProductPurchasePrice::class, [...$this->arguments, 'fourn_id' => $this->customerId])
        ->assertHasErrors(["Third party {$this->customerId} is not a supplier."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("products/{$this->productId}/purchase_prices"))->toBe([]);
});

it('adds nothing for a supplier that does not exist', function () {
    $this->callTool(AddProductPurchasePrice::class, [...$this->arguments, 'fourn_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("products/{$this->productId}/purchase_prices"))->toBe([]);
});

it('reports a product that does not exist', function () {
    $this->callTool(AddProductPurchasePrice::class, [...$this->arguments, 'product_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(AddProductPurchasePrice::class, [...$this->arguments, ...$arguments], $message);
})->with([
    'negative price' => [['buyprice' => -1], 'buyprice'],
    'price as text' => [['buyprice' => 'cheap'], 'buyprice'],
    'zero quantity' => [['qty' => 0], 'qty'],
    'negative quantity' => [['qty' => -2], 'qty'],
    'VAT rate above 100' => [['tva_tx' => 101], 'tva tx'],
    'lowercase base' => [['price_base_type' => 'ht'], 'The price_base_type argument must be one of: HT, TTC.'],
    'blank supplier reference' => [['ref_fourn' => '  '], 'ref fourn'],
    'supplier reference too long' => [['ref_fourn' => str_repeat('x', 129)], 'ref fourn'],
    'zero supplier' => [['fourn_id' => 0], 'fourn id'],
    'supplier name' => [['fourn_id' => 'LDLC'], 'fourn id'],
    'negative availability' => [['availability' => -1], 'availability'],
    'unknown argument' => [['multicurrency_code' => 'EUR'], 'Unknown argument(s): multicurrency_code.'],
]);

it('requires the product, the supplier, the price, the supplier reference and the VAT rate', function (string $missing) {
    $arguments = $this->arguments;
    unset($arguments[$missing]);

    $this->assertRefusedLocally(AddProductPurchasePrice::class, $arguments, str_replace('_', ' ', $missing));
})->with(['product_id', 'fourn_id', 'buyprice', 'ref_fourn', 'tva_tx']);
