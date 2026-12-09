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

// Records the answers the order tool tests replay. The instance holds few
// orders, so the test creates a draft order with a product line and a
// dated service line, and a cancelled one, and records the list queries
// of get_orders over the latest orders and the detail of the draft.
it('records the order fixtures', function () {
    $customer = $this->seedThirdParty();
    $product = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'properties' => 'id'])[0]['id'];

    $draft = $this->seedOrder($customer, ['ref_client' => 'PO-123', 'note_public' => 'Public note', 'delivery_date' => time() + 86400 * 7], [
        ['fk_product' => (int) $product, 'qty' => 2, 'subprice' => 1500, 'tva_tx' => 11, 'desc' => 'Product line'],
        ['product_type' => 1, 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 22, 'desc' => 'Service line', 'date_start' => time(), 'date_end' => time() + 86400 * 30],
    ]);
    $this->seedOrder($customer, [], [['product_type' => 1, 'qty' => 1, 'subprice' => 100, 'tva_tx' => 0, 'desc' => 'Cancelled line']], -1);

    $recent = ['sortfield' => 't.rowid', 'sortorder' => 'DESC'];

    $this->recordFixtures('order', [
        'list' => $this->raw->list('orders', ['limit' => 3, 'properties' => app(ResponseShaper::class)->properties('order'), ...$recent]),
        'list-with-lines' => $this->raw->list('orders', ['limit' => 2, 'properties' => 'id,ref,total_ttc,lines', ...$recent]),
        'detail' => $this->raw->get("orders/{$draft}"),
    ]);
});
