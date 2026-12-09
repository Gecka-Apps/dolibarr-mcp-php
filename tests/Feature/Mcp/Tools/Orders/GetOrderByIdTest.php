<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\GetOrderById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['commande.lire']);
    $this->dolibarr->respond('GET', 'orders/62', $this->dolibarrFixture('order/detail'));
});

it('returns the whole order with dates, reduced lines and no payment link', function () {
    $order = DolibarrServer::tool(GetOrderById::class, ['order_id' => 62])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'orders/62', 'data' => []]])
        ->and($order)->toMatchArray([
            'id' => '1006',
            'ref' => 'REF-0002',
            'socid' => '1832',
            'status' => '0',
            'date' => '2026-12-02',
            'date_commande' => '2026-12-02',
            'delivery_date' => '2026-12-09T10:36:48+11:00',
            'date_creation' => '2026-12-02T10:36:48+11:00',
            'date_validation' => null,
        ])
        ->and($order)->toHaveKey('note_private')
        ->and($order)->not->toHaveKey('online_payment_url')
        ->and($order['lines'])->toHaveCount(2)
        ->and(array_keys($order['lines'][1]))->toEqualCanonicalizing(EntityDefinition::of('order')->lineFields())
        ->and($order['lines'][1])->toMatchArray([
            'id' => '755',
            'date_start' => '2026-12-02T10:36:48+11:00',
            'date_end' => '2027-01-01T10:36:48+11:00',
        ]);
});

it('returns only the named fields, the payment link included when named', function () {
    $order = DolibarrServer::tool(GetOrderById::class, ['order_id' => 62, 'fields' => 'id,ref,online_payment_url'])->assertOk()->json();

    expect($order)->toBe(['id' => '1006', 'ref' => 'REF-0002', 'online_payment_url' => 'https://erp.example.test/online_payment_url/1']);
});

it('says which fields return only on request', function () {
    $schema = DolibarrServer::tools()->definition('get_order_by_id')['inputSchema'];

    expect($schema['required'])->toBe(['order_id'])
        ->and($schema['properties']['fields']['description'])->toContain('online_payment_url');
});

it('refuses a field the order does not have', function () {
    DolibarrServer::tool(GetOrderById::class, ['order_id' => 62, 'fields' => 'id,customer_name'])
        ->assertHasErrors(['Unknown field(s): customer_name.']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(GetOrderById::class, ['order_id' => $id])->assertHasErrors(['order id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -1, 'CO2412-0001', 1.5]);

it('reports an unknown order', function () {
    $this->dolibarr->respond('GET', 'orders/999999', new DolibarrApiException('Not Found: Order not found', 404));

    DolibarrServer::tool(GetOrderById::class, ['order_id' => 999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Order not found']);
});
