<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Orders\GetOrderById;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->order = $this->seedOrder($this->seedThirdParty(), ['ref_client' => 'PO-LIVE', 'note_private' => 'Private', 'delivery_date' => time() + 86400 * 7], [
            ['product_type' => 1, 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 0, 'desc' => 'Dated service', 'date_start' => time(), 'date_end' => time() + 86400 * 30],
            ['product_type' => 0, 'qty' => 3, 'subprice' => 100, 'tva_tx' => 11, 'desc' => 'Free product'],
        ]);
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

it('returns the whole order with formatted dates, reduced lines and no payment link', function () {
    $order = $this->callTool(GetOrderById::class, ['order_id' => $this->order])->assertOk()->json();

    expect($order)->toMatchArray(['id' => (string) $this->order, 'ref_client' => 'PO-LIVE', 'note_private' => 'Private', 'status' => '0'])
        ->and($order)->not->toHaveKey('online_payment_url')
        ->and($order['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($order['delivery_date'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/')
        ->and($order['lines'])->toHaveCount(2)
        ->and($order['lines'][0]['date_start'])->not->toBeNull();

    foreach ($order['lines'] as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('order')->lineFields()))->toBe([]);
    }

    $this->assertNoRawTimestamps($order, 'order');
});

it('returns only the named fields, the payment link when named', function () {
    $order = $this->callTool(GetOrderById::class, ['order_id' => $this->order, 'fields' => 'id,ref,online_payment_url'])->assertOk()->json();

    expect(array_keys($order))->toBe(['id', 'ref', 'online_payment_url'])
        ->and($order['online_payment_url'])->toContain('securekey=');
});

it('refuses a field the order does not have', function () {
    $this->callTool(GetOrderById::class, ['order_id' => $this->order, 'fields' => 'id,customer_name'])
        ->assertHasErrors(['Unknown field(s): customer_name.']);
});

it('reports an order that does not exist', function () {
    $this->callTool(GetOrderById::class, ['order_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    $this->assertRefusedLocally(GetOrderById::class, ['order_id' => $id], 'order id');
})->with([0, -1, 'CO2412-0001', 1.5, '']);

it('refuses unknown arguments', function () {
    $this->assertRefusedLocally(GetOrderById::class, ['order_id' => $this->order, 'contact_list' => 1], 'Unknown argument(s): contact_list.');
});
