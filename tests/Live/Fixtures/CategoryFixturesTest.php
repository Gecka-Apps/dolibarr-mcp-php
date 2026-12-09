<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the category tool tests replay: the list query of
// get_categories with its default properties over every type, the detail
// of a product category holding products, and the categories of one of
// those products.
it('records the category fixtures', function () {
    $categories = $this->raw->list('categories', ['limit' => 100, 'type' => 'product', 'properties' => 'id']);
    $chosen = null;
    $productId = null;

    foreach ($categories as $category) {
        $products = $this->raw->list('products', ['limit' => 1, 'category' => (int) $category['id'], 'properties' => 'id']);

        if ($products !== []) {
            [$chosen, $productId] = [(int) $category['id'], (int) $products[0]['id']];

            break;
        }
    }

    expect($chosen)->not->toBeNull('No product category holds a product.');

    $this->recordFixtures('category', [
        'list' => $this->raw->list('categories', ['limit' => 10, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => app(ResponseShaper::class)->properties('category')]),
        'detail' => $this->raw->get("categories/{$chosen}"),
        'product-categories' => $this->raw->list("products/{$productId}/categories"),
    ]);
});
