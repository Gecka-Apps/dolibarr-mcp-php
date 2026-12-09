<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\UpdateOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Midnight of 2026-12-02 in the zone of the fixtures, Pacific/Noumea. */
const UPDATE_ORDER_DEC_2 = 1796130000;

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['commande.creer']);
    $this->order = $this->dolibarrFixture('order/detail');
    $this->dolibarr->respond('GET', 'orders/62', $this->order);
    $this->dolibarr->respond('PUT', 'orders/62', $this->order);
});

it('sends only the changed fields, the order date as date_commande', function () {
    $result = DolibarrServer::tool(UpdateOrder::class, [
        'order_id' => 62,
        'date' => '2026-12-02',
        'delivery_date' => '2026-12-09',
        'ref_client' => 'PO-456',
        'note_public' => 'New public note',
        'note_private' => 'New private note',
    ])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'orders/62', 'data' => []],
        ['method' => 'PUT', 'path' => 'orders/62', 'data' => [
            'ref_client' => 'PO-456',
            'note_public' => 'New public note',
            'note_private' => 'New private note',
            'date_commande' => UPDATE_ORDER_DEC_2,
            'delivery_date' => UPDATE_ORDER_DEC_2 + 7 * 86400,
        ]],
    ])
        ->and(array_keys($result))->toEqualCanonicalizing([
            'id', 'ref', 'ref_client', 'socid', 'status', 'date', 'delivery_date',
            'total_ht', 'total_tva', 'total_ttc', 'note_public', 'note_private', 'date_modification',
        ])
        ->and($result['date'])->toBe('2026-12-02');
});

it('refuses an order that is not a draft, without writing', function (string $status) {
    $this->dolibarr->respond('GET', 'orders/62', [...$this->order, 'status' => $status]);

    DolibarrServer::tool(UpdateOrder::class, ['order_id' => 62, 'note_public' => 'Late change'])
        ->assertHasErrors(["Order REF-0002 is not a draft (status {$status}): only a draft can be changed."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['1', '2', '3', '-1']);

it('refuses a call that changes nothing, before calling Dolibarr', function () {
    DolibarrServer::tool(UpdateOrder::class, ['order_id' => 62])->assertHasErrors(['Nothing to change']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateOrder::class, ['order_id' => 62, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'date in another format' => [['date' => '2/12/2026'], 'date'],
    'empty reference' => [['ref_client' => ''], 'ref client'],
    'customer change' => [['socid' => 18], 'Unknown argument(s): socid.'],
    'status change' => [['status' => 1], 'Unknown argument(s): status.'],
]);

it('reports an unknown order', function () {
    $this->dolibarr->respond('GET', 'orders/62', new DolibarrApiException('Not Found: Order not found', 404));

    DolibarrServer::tool(UpdateOrder::class, ['order_id' => 62, 'note_public' => 'x'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Order not found']);
});
