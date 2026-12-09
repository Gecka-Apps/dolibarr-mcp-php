<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\DolibarrDates;
use App\Mcp\Tools\Orders\CreateOrder;
use Carbon\CarbonImmutable;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->customer = $this->seedThirdParty();

    // Create an order through the tool, remember it for deletion and
    // return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateOrder::class, $arguments)->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->track('orders', $result['id']);

        return $this->raw->get("orders/{$result['id']}");
    };
});

afterEach(function () {
    $this->deleteSeeds();
});

it('creates a draft order with every field, dates at midnight in the server zone', function () {
    $zone = app(DolibarrDates::class)->timezone;

    $stored = ($this->create)([
        'socid' => $this->customer,
        'date' => '2026-11-15',
        'delivery_date' => '2026-12-20',
        'ref_client' => 'PO-LIVE-1',
        'note_public' => 'MCP live test public',
        'note_private' => 'MCP live test private',
    ]);

    expect($stored)->toMatchArray([
        'socid' => (string) $this->customer,
        'status' => '0',
        'ref_client' => 'PO-LIVE-1',
        'note_public' => 'MCP live test public',
        'note_private' => 'MCP live test private',
        'lines' => [],
    ])
        ->and((int) $stored['date_commande'])->toBe(CarbonImmutable::parse('2026-11-15', $zone)->getTimestamp())
        ->and((int) $stored['delivery_date'])->toBe(CarbonImmutable::parse('2026-12-20', $zone)->getTimestamp());
});

it('creates the order of a restricted user after checking the customer before 23.0.3, which checks it itself', function () {
    $this->actAsRestrictedUser();

    ($this->create)(['socid' => $this->customer, 'date' => '2026-11-15']);

    expect(array_column($this->dolibarr->calls, 'path'))
        ->toBe(app(DolibarrVersion::class)->atLeast('23.0.3') ? ['orders'] : ['thirdparties/' . $this->customer, 'orders']);
});

it('refuses for a restricted user a customer that does not exist, without creating anything', function () {
    $this->actAsRestrictedUser();
    $checked = app(DolibarrVersion::class)->atLeast('23.0.3');

    $this->callTool(CreateOrder::class, ['socid' => 999999999, 'date' => '2026-11-15'])
        ->assertHasErrors([$checked ? 'with id=999999999 not found or not allowed' : 'Third party 999999999 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe([$checked ? 'POST' : 'GET']);
});

it('reports the refusal of Dolibarr for a customer that does not exist', function () {
    $this->callTool(CreateOrder::class, ['socid' => 999999999, 'date' => '2026-11-15'])->assertHasErrors(['Dolibarr refused the request']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateOrder::class, $arguments, $message);
})->with([
    'no customer' => [['date' => '2026-12-02'], 'socid'],
    'no date' => [['socid' => 1], 'date'],
    'customer 0' => [['socid' => 0, 'date' => '2026-12-02'], 'socid'],
    'customer as a name' => [['socid' => 'ACME', 'date' => '2026-12-02'], 'socid'],
    'date in another format' => [['socid' => 1, 'date' => '02/12/2026'], 'date'],
    'impossible date' => [['socid' => 1, 'date' => '2026-02-30'], 'date'],
    'timestamp as date' => [['socid' => 1, 'date' => 1796130000], 'date'],
    'delivery date-time' => [['socid' => 1, 'date' => '2026-12-02', 'delivery_date' => '2026-12-20T10:00:00+11:00'], 'delivery date'],
    'empty reference' => [['socid' => 1, 'date' => '2026-12-02', 'ref_client' => ''], 'ref client'],
    'reference too long' => [['socid' => 1, 'date' => '2026-12-02', 'ref_client' => str_repeat('x', 256)], 'ref client'],
    'customer_id instead of socid' => [['customer_id' => 1, 'date' => '2026-12-02'], 'Unknown argument(s): customer_id.'],
    'lines' => [['socid' => 1, 'date' => '2026-12-02', 'lines' => []], 'Unknown argument(s): lines.'],
]);
