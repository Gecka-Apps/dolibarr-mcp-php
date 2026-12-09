<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Mcp\Tools\SupplierOrders\UpdateSupplierOrder;
use Carbon\CarbonImmutable;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->supplier = $this->seedThirdParty();
        $this->order = $this->seedSupplierOrder($this->supplier, [
            'ref_supplier' => 'MCP-LIVE-BEFORE',
            'note_public' => 'Public before',
            'note_private' => 'Private before',
            'lines' => [['desc' => 'MCP live test line', 'qty' => 2, 'subprice' => 100, 'tva_tx' => 0, 'product_type' => 1]],
        ]);
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

it('changes every header field of a draft and returns the order', function () {
    $zone = app(DolibarrDates::class)->timezone;

    $result = $this->callTool(UpdateSupplierOrder::class, [
        'order_id' => $this->order,
        'ref_supplier' => 'MCP-LIVE-AFTER',
        'delivery_date' => '2026-12-24',
        'note_public' => 'Public after',
        'note_private' => 'Private after',
    ])->assertOk()->json();

    $stored = $this->raw->get("supplierorders/{$this->order}");

    expect($stored)->toMatchArray(['ref_supplier' => 'MCP-LIVE-AFTER', 'note_public' => 'Public after', 'note_private' => 'Private after', 'status' => '0', 'socid' => (string) $this->supplier])
        ->and((int) $stored['delivery_date'])->toBe(CarbonImmutable::parse('2026-12-24', $zone)->getTimestamp())
        ->and($stored['lines'])->toHaveCount(1)
        ->and($result)->toMatchArray(['id' => (string) $this->order, 'ref_supplier' => 'MCP-LIVE-AFTER', 'note_private' => 'Private after'])
        ->and($result['delivery_date'])->toStartWith('2026-12-24T00:00:00');

    $this->assertNoRawTimestamps($result, 'supplier order');
});

it('keeps the fields it is not given', function () {
    $before = $this->raw->get("supplierorders/{$this->order}");

    $this->callTool(UpdateSupplierOrder::class, ['order_id' => $this->order, 'note_private' => 'Only this'])->assertOk();

    $after = $this->raw->get("supplierorders/{$this->order}");

    expect($after['note_private'])->toBe('Only this');

    foreach (['ref_supplier', 'note_public', 'delivery_date', 'date_creation', 'socid', 'total_ht', 'total_ttc', 'cond_reglement_id', 'mode_reglement_id', 'fk_project', 'user_author_id'] as $field) {
        expect($after[$field])->toBe($before[$field], "{$field} changed.");
    }
});

it('refuses an order that is no longer a draft and leaves it untouched', function (int $status) {
    $this->raw->put("supplierorders/{$this->order}", ['status' => $status]);

    $this->callTool(UpdateSupplierOrder::class, ['order_id' => $this->order, 'note_public' => 'Late change'])
        ->assertHasErrors(["is not a draft (status {$status})"]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and($this->raw->get("supplierorders/{$this->order}")['note_public'])->toBe('Public before');
})->with([1, 2, 3, 5, 6, 9]);

it('reports a supplier order that does not exist', function () {
    $this->callTool(UpdateSupplierOrder::class, ['order_id' => 999999999, 'note_public' => 'x'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateSupplierOrder::class, ['order_id' => $this->order, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'order date' => [['date' => '2026-12-02'], 'Unknown argument(s): date.'],
    'supplier change' => [['socid' => 1], 'Unknown argument(s): socid.'],
    'status change' => [['status' => 2], 'Unknown argument(s): status.'],
    'delivery date-time' => [['delivery_date' => '2026-12-24 10:00:00'], 'delivery date'],
    'reference too long' => [['ref_supplier' => str_repeat('x', 256)], 'ref supplier'],
    'empty note' => [['note_private' => ''], 'note private'],
]);
