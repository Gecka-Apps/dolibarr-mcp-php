<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Products\GetProductsByCategory;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    $this->categoryId = null;
    $this->members = [];

    foreach ($this->raw->list('categories', ['limit' => 100, 'type' => 'product', 'properties' => 'id']) as $category) {
        $members = $this->raw->list('products', ['limit' => 100, 'category' => (int) $category['id'], 'properties' => 'id']);

        if (count($members) >= 2) {
            $this->categoryId = (int) $category['id'];
            $this->members = array_column($members, 'id');

            break;
        }
    }
});

it('returns the products of the category in the summary shape, and only them', function () {
    if ($this->categoryId === null) {
        $this->markTestSkipped('No product category holds two products.');
    }

    $page = $this->callTool(GetProductsByCategory::class, ['category_id' => $this->categoryId, 'limit' => 100])->assertOk()->json();

    expect(array_column($page['items'], 'id'))->toEqualCanonicalizing($this->members);

    foreach ($page['items'] as $product) {
        expect(array_diff(array_keys($product), EntityDefinition::of('product')->summary()))->toBe([]);
    }
});

it('pages, sorts and narrows the fields through the product list', function () {
    if ($this->categoryId === null) {
        $this->markTestSkipped('No product category holds two products.');
    }

    $first = $this->callTool(GetProductsByCategory::class, ['category_id' => $this->categoryId, 'limit' => 1, 'sortfield' => 'ref', 'sortorder' => 'DESC', 'fields' => 'id,ref'])->assertOk()->json();
    $second = $this->callTool(GetProductsByCategory::class, ['category_id' => $this->categoryId, 'limit' => 1, 'page' => 2, 'sortfield' => 'ref', 'sortorder' => 'DESC', 'fields' => 'id,ref'])->assertOk()->json();

    expect($first['count'])->toBe(1)
        ->and($second['count'])->toBe(1)
        ->and(array_keys($first['items'][0]))->toBe(['id', 'ref'])
        ->and($first['items'][0]['id'])->not->toBe($second['items'][0]['id']);
    $this->assertOrdered([$first['items'][0]['ref'], $second['items'][0]['ref']], 'DESC', 'text', 'products of the category by ref');
});

it('refuses a category that is not a product category', function () {
    $other = $this->raw->list('categories', ['limit' => 1, 'type' => 'customer', 'properties' => 'id'])[0] ?? null;

    if ($other === null) {
        $this->markTestSkipped('No customer category.');
    }

    $this->callTool(GetProductsByCategory::class, ['category_id' => (int) $other['id']])
        ->assertHasErrors(["Category {$other['id']} is a customer category, not a product category."]);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('reports a category that does not exist', function () {
    $this->callTool(GetProductsByCategory::class, ['category_id' => 999999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProductsByCategory::class, $arguments, $message);
})->with([
    'missing category' => [[], 'category id'],
    'zero category' => [['category_id' => 0], 'category id'],
    'category label' => [['category_id' => 'SMS'], 'category id'],
    'limit above the maximum' => [['category_id' => 4, 'limit' => 101], 'limit'],
    'unknown sort field' => [['category_id' => 4, 'sortfield' => 'c.fk_categorie'], 'The sortfield argument must be one of: '],
    'unknown argument' => [['category_id' => 4, 'type' => 'product'], 'Unknown argument(s): type.'],
]);
