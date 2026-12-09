<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\AddProductPurchasePrice;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['produit.creer', 'societe.lire']);
    $this->dolibarr->respond('GET', 'thirdparties/57', ['id' => '57', 'fournisseur' => '1']);
    $this->dolibarr->respond('POST', 'products/174/purchase_prices', 126);
    $this->arguments = ['product_id' => 174, 'fourn_id' => 57, 'buyprice' => 99.5, 'ref_fourn' => ' LDLC-1 ', 'tva_tx' => 0];
});

it('checks the supplier, then adds the price in company currency at rate 1', function () {
    DolibarrServer::tool(AddProductPurchasePrice::class, $this->arguments)
        ->assertOk()
        ->assertSee('{"product_fourn_price_id":126}');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'thirdparties/57', 'data' => []],
        [
            'method' => 'POST',
            'path' => 'products/174/purchase_prices',
            'data' => [
                'qty' => 1.0,
                'buyprice' => 99.5,
                'price_base_type' => 'HT',
                'fourn_id' => 57,
                'availability' => 0,
                'ref_fourn' => 'LDLC-1',
                'tva_tx' => 0.0,
                'multicurrency_buyprice' => 99.5,
                'multicurrency_price_base_type' => 'HT',
                'multicurrency_tx' => 1,
            ],
        ],
    ]);
});

it('sends the quantity, base and availability given', function () {
    DolibarrServer::tool(AddProductPurchasePrice::class, [...$this->arguments, 'qty' => 10, 'price_base_type' => 'TTC', 'availability' => 2])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toMatchArray([
        'qty' => 10.0,
        'price_base_type' => 'TTC',
        'multicurrency_price_base_type' => 'TTC',
        'availability' => 2,
    ]);
});

it('refuses a third party that is not a supplier, adding nothing', function () {
    $this->dolibarr->respond('GET', 'thirdparties/57', ['id' => '57', 'fournisseur' => '0']);

    DolibarrServer::tool(AddProductPurchasePrice::class, $this->arguments)->assertHasErrors(['Third party 57 is not a supplier.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('adds nothing for a supplier that does not exist or that the user cannot see', function (int $status) {
    $this->dolibarr->respond('GET', 'thirdparties/57', new DolibarrApiException('Refused', $status));

    DolibarrServer::tool(AddProductPurchasePrice::class, $this->arguments)->assertHasErrors(["Dolibarr refused the request (HTTP {$status}): Refused"]);

    expect($this->dolibarr->calls)->toHaveCount(1);
})->with([403, 404]);

it('refuses invalid values before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(AddProductPurchasePrice::class, [...$this->arguments, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'negative price' => [['buyprice' => -1], 'buyprice'],
    'zero quantity' => [['qty' => 0], 'qty'],
    'VAT rate above 100' => [['tva_tx' => 150], 'tva tx'],
    'unknown base' => [['price_base_type' => 'HTT'], 'The price_base_type argument must be one of: HT, TTC.'],
    'blank supplier reference' => [['ref_fourn' => ' '], 'ref fourn'],
    'supplier reference too long' => [['ref_fourn' => str_repeat('x', 129)], 'ref fourn'],
    'negative availability' => [['availability' => -1], 'availability'],
    'unknown argument' => [['currency' => 'EUR'], 'Unknown argument(s): currency.'],
]);

it('requires the product, the supplier, the price, the supplier reference and the VAT rate', function (string $missing) {
    $arguments = $this->arguments;
    unset($arguments[$missing]);

    DolibarrServer::tool(AddProductPurchasePrice::class, $arguments)->assertHasErrors([str_replace('_', ' ', $missing)]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['product_id', 'fourn_id', 'buyprice', 'ref_fourn', 'tva_tx']);
