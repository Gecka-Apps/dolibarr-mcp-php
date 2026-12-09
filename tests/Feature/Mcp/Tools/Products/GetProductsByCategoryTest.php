<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\GetProductsByCategory;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire', 'categorie.lire']);
    $this->category = $this->dolibarrFixture('category/detail');
    $this->dolibarr->respond('GET', "categories/{$this->category['id']}", $this->category);
});

it('checks the category, then pages through the product list filtered on it', function () {
    $this->dolibarr->respond('GET', 'products', $this->dolibarrFixture('product/list'));

    $page = DolibarrServer::tool(GetProductsByCategory::class, ['category_id' => (int) $this->category['id'], 'limit' => 2, 'page' => 2])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => "categories/{$this->category['id']}", 'data' => []],
        [
            'method' => 'GET',
            'path' => 'products',
            'data' => [
                'limit' => 2,
                'page' => 1,
                'sortfield' => 't.rowid',
                'sortorder' => 'ASC',
                'properties' => 'id,ref,label,price,price_ttc,tva_tx,status,status_buy,type,stock_reel,barcode',
                'category' => (int) $this->category['id'],
            ],
        ],
    ])
        ->and($page['count'])->toBe(3)
        ->and($page['page'])->toBe(2);
});

it('refuses a category of another type', function () {
    $this->dolibarr->respond('GET', 'categories/2', [...$this->category, 'id' => '2', 'type' => '2']);

    DolibarrServer::tool(GetProductsByCategory::class, ['category_id' => 2])
        ->assertHasErrors(['Category 2 is a customer category, not a product category.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('reports a category that does not exist', function () {
    $this->dolibarr->respond('GET', 'categories/999', new DolibarrApiException('Not Found: category not found', 404));

    DolibarrServer::tool(GetProductsByCategory::class, ['category_id' => 999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: category not found']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProductsByCategory::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing category' => [[], 'category id'],
    'category zero' => [['category_id' => 0], 'category id'],
    'category label' => [['category_id' => 'SMS'], 'category id'],
    'limit above the maximum' => [['category_id' => 4, 'limit' => 500], 'limit'],
    'unknown argument' => [['category_id' => 4, 'type' => 'product'], 'Unknown argument(s): type.'],
]);
