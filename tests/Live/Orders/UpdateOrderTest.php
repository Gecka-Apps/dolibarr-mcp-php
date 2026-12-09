<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Mcp\Tools\Orders\UpdateOrder;
use Carbon\CarbonImmutable;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->customer = $this->seedThirdParty();
        $this->order = $this->seedOrder($this->customer, ['ref_client' => 'PO-BEFORE', 'note_public' => 'Public before', 'note_private' => 'Private before'], [
            ['product_type' => 1, 'qty' => 2, 'subprice' => 100, 'tva_tx' => 0, 'desc' => 'MCP live test line'],
        ]);
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

it('changes every header field of a draft and returns the order', function () {
    $zone = app(DolibarrDates::class)->timezone;

    $result = $this->callTool(UpdateOrder::class, [
        'order_id' => $this->order,
        'date' => '2026-10-01',
        'delivery_date' => '2026-12-24',
        'ref_client' => 'PO-AFTER',
        'note_public' => 'Public after',
        'note_private' => 'Private after',
    ])->assertOk()->json();

    $stored = $this->raw->get("orders/{$this->order}");

    expect($stored)->toMatchArray(['ref_client' => 'PO-AFTER', 'note_public' => 'Public after', 'note_private' => 'Private after', 'status' => '0', 'socid' => (string) $this->customer])
        ->and((int) $stored['date_commande'])->toBe(CarbonImmutable::parse('2026-10-01', $zone)->getTimestamp())
        ->and((int) $stored['delivery_date'])->toBe(CarbonImmutable::parse('2026-12-24', $zone)->getTimestamp())
        ->and($stored['lines'])->toHaveCount(1)
        ->and($result)->toMatchArray(['id' => (string) $this->order, 'date' => '2026-10-01', 'ref_client' => 'PO-AFTER', 'note_private' => 'Private after'])
        ->and($result)->not->toHaveKey('online_payment_url');

    $this->assertNoRawTimestamps($result, 'order');
});

it('keeps the fields it is not given', function () {
    $before = $this->raw->get("orders/{$this->order}");

    $this->callTool(UpdateOrder::class, ['order_id' => $this->order, 'note_public' => 'Only this'])->assertOk();

    $after = $this->raw->get("orders/{$this->order}");

    expect($after['note_public'])->toBe('Only this');

    foreach (['ref_client', 'note_private', 'date_commande', 'delivery_date', 'socid', 'total_ht', 'total_ttc', 'cond_reglement_id', 'mode_reglement_id', 'fk_project'] as $field) {
        expect($after[$field])->toBe($before[$field], "{$field} changed.");
    }
});

it('refuses an order that is not a draft and leaves it untouched', function (int $status) {
    $this->raw->put("orders/{$this->order}", ['status' => $status]);

    $this->callTool(UpdateOrder::class, ['order_id' => $this->order, 'note_public' => 'Late change'])
        ->assertHasErrors(["is not a draft (status {$status})"]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("orders/{$this->order}")['note_public'])->toBe('Public before');
})->with([1, 2, 3, -1]);

it('reports an order that does not exist', function () {
    $this->callTool(UpdateOrder::class, ['order_id' => 999999999, 'note_public' => 'x'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateOrder::class, ['order_id' => $this->order, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'date in another format' => [['date' => '1/10/2026'], 'date'],
    'empty note' => [['note_public' => ''], 'note public'],
    'customer change' => [['socid' => 1], 'Unknown argument(s): socid.'],
    'status change' => [['status' => 1], 'Unknown argument(s): status.'],
    'raw order date' => [['date_commande' => 1796130000], 'Unknown argument(s): date_commande.'],
    'order 0' => [['order_id' => 0, 'note_public' => 'x'], 'order id'],
]);
