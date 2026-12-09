<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\FixtureAnonymizer;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the product tool tests replay: the list query of
// get_products with its default properties on the latest products on sale
// with a price, a search page in the standard tier, and the detail and
// purchase prices of a product that has supplier prices. The product is
// one whose anonymized amounts leave no original value behind, which a
// rate equal to an amount would.
it('records the product fixtures', function () {
    $priced = array_keys($this->raw->get('products/purchase_prices', ['limit' => 20, 'sortfield' => 't.rowid', 'sortorder' => 'DESC']));
    $answers = null;

    foreach ($priced as $productId) {
        $candidate = [
            'detail' => $this->raw->get("products/{$productId}"),
            'purchase-prices' => $this->raw->get("products/{$productId}/purchase_prices"),
        ];
        $anonymizer = new FixtureAnonymizer();
        $anonymizer->anonymize($candidate);

        if ($anonymizer->survivors() === []) {
            $answers = $candidate;

            break;
        }
    }

    expect($answers)->not->toBeNull('No product with purchase prices can be anonymized cleanly.');

    $recent = ['limit' => 3, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'sqlfilters' => '(t.tosell:=:1) and (t.price:>:0)'];

    $this->recordFixtures('product', [
        'list' => $this->raw->list('products', [...$recent, 'properties' => app(ResponseShaper::class)->properties('product')]),
        'search' => $this->raw->list('products', [...$recent, 'properties' => app(ResponseShaper::class)->properties('product:standard')]),
        ...$answers,
    ]);
});
