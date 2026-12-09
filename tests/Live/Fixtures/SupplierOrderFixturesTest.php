<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToRecord();
});

afterEach(function () {
    $this->deleteSeeds();
});

// Records the answers the supplier order tool tests replay. The instance
// holds no supplier order, so the test creates a draft with a product line
// and a free service line, and a validated one, and records the list
// query of get_supplier_orders and the detail of the draft.
it('records the supplier order fixtures', function () {
    $supplier = $this->seedThirdParty();
    $product = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'properties' => 'id'])[0]['id'];

    $draft = $this->seedSupplierOrder($supplier, [
        'ref_supplier' => 'SUP-REF-1',
        'note_public' => 'Public note',
        'delivery_date' => time() + 86400 * 14,
        'lines' => [
            ['fk_product' => (int) $product, 'qty' => 3, 'subprice' => 1200, 'tva_tx' => 11, 'product_type' => 0, 'desc' => 'Product line', 'ref_supplier' => 'SUP-PROD-1'],
            ['qty' => 1, 'subprice' => 5000, 'tva_tx' => 22, 'product_type' => 1, 'desc' => 'Service line'],
        ],
    ]);
    $this->seedSupplierOrder($supplier, ['lines' => [['qty' => 1, 'subprice' => 100, 'tva_tx' => 0, 'product_type' => 1, 'desc' => 'Validated line']]], 1);

    $recent = ['sortfield' => 't.rowid', 'sortorder' => 'DESC'];

    $this->recordFixtures('supplier_order', [
        'list' => $this->raw->list('supplierorders', ['limit' => 3, 'properties' => app(ResponseShaper::class)->properties('supplier_order'), ...$recent]),
        'detail' => $this->raw->get("supplierorders/{$draft}"),
    ]);
});
