<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\GetProductCategories;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire', 'categorie.lire']);
});

it('checks the product exists, then returns its categories with their type names', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '18']]);
    $this->dolibarr->respond('GET', 'products/18/categories', $this->dolibarrFixture('category/product-categories'));

    $result = DolibarrServer::tool(GetProductCategories::class, ['product_id' => 18])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'products', 'data' => ['limit' => 1, 'properties' => 'id', 'sqlfilters' => '(t.rowid:=:18)']],
        ['method' => 'GET', 'path' => 'products/18/categories', 'data' => []],
    ])
        ->and($result)->toBe(['count' => 1, 'items' => [['id' => '4', 'fk_parent' => 0, 'label' => 'Label 3', 'type' => 'product']]]);
});

it('returns an empty list for a product without category', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '18']]);
    $this->dolibarr->respond('GET', 'products/18/categories', []);

    DolibarrServer::tool(GetProductCategories::class, ['product_id' => 18])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('reports a product that does not exist instead of an empty list', function () {
    $this->dolibarr->respond('GET', 'products', []);

    DolibarrServer::tool(GetProductCategories::class, ['product_id' => 999999])->assertHasErrors(['Product 999999 not found.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProductCategories::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'fields' => [['product_id' => 1, 'fields' => 'id'], 'Unknown argument(s): fields.'],
]);
