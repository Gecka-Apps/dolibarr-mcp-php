<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Entities\Order;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Orders\GetOrders;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    // Three orders of one new customer, of different dates and amounts,
    // so a page always has something to sort and filter.
    $this->seeding(function () {
        $this->customer = $this->seedThirdParty();
        $this->orders = [
            $this->seedOrder($this->customer, ['date' => time() - 86400 * 40, 'ref_client' => 'B-REF'], [['product_type' => 1, 'qty' => 1, 'subprice' => 300, 'tva_tx' => 0, 'desc' => 'MCP live test line']]),
            $this->seedOrder($this->customer, ['date' => time() - 86400 * 3, 'ref_client' => 'A-REF', 'delivery_date' => time() + 86400], [['product_type' => 0, 'qty' => 2, 'subprice' => 50, 'tva_tx' => 11, 'desc' => 'MCP live test line', 'date_start' => time()]]),
            $this->seedOrder($this->customer, ['date' => time()], [], 1),
        ];
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

/** Sortable order fields holding text. */
const LIVE_GET_ORDERS_TEXT_FIELDS = ['ref', 'ref_ext', 'ref_client'];

it('returns a page of orders in the summary shape, with calendar dates and no payment link', function () {
    $page = $this->callTool(GetOrders::class, ['sortfield' => 'id', 'sortorder' => 'DESC'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $order) {
        expect(array_diff(array_keys($order), EntityDefinition::of('order')->summary()))->toBe([])
            ->and($order)->not->toHaveKey('online_payment_url')
            ->and($order['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        $this->assertNoRawTimestamps($order, 'order');
    }
});

it('writes the dates of the configured zone, which matches Dolibarr', function () {
    $dateFields = array_keys(array_filter(EntityDefinition::of('order')->dates(), fn(string $kind): bool => $kind === DolibarrDates::DATE));
    $raw = $this->raw->list('orders', ['limit' => 50, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => implode(',', ['id', ...$dateFields])]);

    expect($raw)->not->toBe([]);

    foreach ($raw as $order) {
        $this->assertConfiguredZoneMatches($order, $dateFields);
    }
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'sortfield' => $field, 'sortorder' => $order, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_ORDERS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('order')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBe(3);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "orders by {$field}");
})->with(fn(): array => EntityDefinition::of('order')->sortFields())->with(['ASC', 'DESC']);

it('filters on every status, alone and with the customer', function (string $status) {
    $code = Order::STATUS_CODES[$status];
    $seeded = $this->seedOrder($this->customer, [], [], $code === 0 ? null : $code);
    $others = array_diff(array_keys(Order::STATUS_CODES), [$status]);

    $mine = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'status' => $status, 'fields' => 'id,status'])->assertOk()->json();
    $all = $this->callTool(GetOrders::class, ['status' => $status, 'limit' => 100, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,status'])->assertOk()->json();
    $other = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'status' => $others[array_key_first($others)], 'fields' => 'id'])->assertOk()->json();

    $expected = array_values(array_filter([...$this->orders, $seeded], fn(int $id): bool => (int) $this->raw->get("orders/{$id}")['status'] === $code));

    expect(array_map(intval(...), array_column($mine['items'], 'id')))->toEqualCanonicalizing($expected)
        ->and(array_values(array_unique(array_column($all['items'], 'status'))))->toBe([(string) $code])
        ->and(array_map(intval(...), array_column($all['items'], 'id')))->toContain($seeded)
        ->and(array_map(intval(...), array_column($other['items'], 'id')))->not->toContain($seeded);
})->with(array_keys(Order::STATUS_CODES));

it('filters on the customer through a criterion, never thirdparty_ids', function (bool $restricted) {
    $other = $this->seedThirdParty();
    $foreign = $this->seedOrder($other);

    if ($restricted) {
        $this->actAsRestrictedUser();
    }

    $page = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'fields' => 'id,socid'])->assertOk()->json();
    $query = $this->dolibarr->calls[0]['data'];

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toEqualCanonicalizing($this->orders)
        ->and(array_unique(array_column($page['items'], 'socid')))->toBe([(string) $this->customer])
        ->and($page['items'])->not->toContain(['id' => (string) $foreign, 'socid' => (string) $other])
        ->and($query)->toMatchArray(['sqlfilters' => "(t.fk_soc:=:{$this->customer})"])->not->toHaveKey('thirdparty_ids');
})->with(['sees every third party' => false, 'restricted' => true]);

it('combines the status and the customer criteria for a restricted user', function () {
    $this->actAsRestrictedUser();

    $page = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'status' => 'validated', 'fields' => 'id'])->assertOk()->json();

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toBe([$this->orders[2]])
        ->and($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe("(t.fk_statut:=:1) and (t.fk_soc:=:{$this->customer})");
});

it('returns an empty page for a customer without orders and past the last page', function () {
    $empty = $this->seedThirdParty();

    $this->callTool(GetOrders::class, ['socid' => $empty])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
    $this->callTool(GetOrders::class, ['socid' => $this->customer, 'page' => 2, 'limit' => 3])->assertOk()->assertSee('{"count":0,"page":2,"items":[]}');
});

it('pages through the orders of a customer', function () {
    $first = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'limit' => 2, 'sortfield' => 'id', 'fields' => 'id'])->assertOk()->json();
    $second = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'limit' => 2, 'page' => 2, 'sortfield' => 'id', 'fields' => 'id'])->assertOk()->json();

    expect(array_map(intval(...), [...array_column($first['items'], 'id'), ...array_column($second['items'], 'id')]))->toBe($this->orders);
});

it('returns the lines reduced to the line fields when asked for them', function () {
    $page = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'sortfield' => 'id', 'fields' => 'id,ref,total_ttc,lines'])->assertOk()->json();

    expect(array_map(fn(array $order): int => count($order['lines']), $page['items']))->toBe([1, 1, 0]);

    foreach ($page['items'] as $order) {
        expect(array_keys($order))->toEqualCanonicalizing(['id', 'ref', 'total_ttc', 'lines']);

        foreach ($order['lines'] as $line) {
            expect(array_diff(array_keys($line), EntityDefinition::of('order')->lineFields()))->toBe([]);
            $this->assertNoRawTimestamps($line, 'line');
        }
    }

    expect($page['items'][1]['lines'][0]['date_start'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/');
});

it('returns the payment link only when it is named', function () {
    $named = $this->callTool(GetOrders::class, ['socid' => $this->customer, 'fields' => 'id,online_payment_url'])->assertOk()->json();
    $default = $this->callTool(GetOrders::class, ['socid' => $this->customer])->assertOk()->json();

    expect($named['items'][0])->toHaveKey('online_payment_url')
        ->and($default['items'][0])->not->toHaveKey('online_payment_url');
});

it('refuses the fields Dolibarr does not return, naming them', function () {
    $this->callTool(GetOrders::class, ['socid' => $this->customer, 'fields' => 'id,ref,lines,customer_name'])
        ->assertHasErrors(['Unknown field(s): customer_name.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses a status the tool does not know', function (mixed $status) {
    $this->assertRefusedLocally(GetOrders::class, ['status' => $status], 'The status argument must be one of: draft, validated, in_process, closed, cancelled.');
})->with(['bogus', 'Validated', 'delivered', '-1']);

it('refuses what Dolibarr cannot sort by, listing the accepted fields', function (string $sortfield) {
    $this->assertRefusedLocally(GetOrders::class, ['sortfield' => $sortfield], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('order')->sortFields()) . '.');
})->with(['SQL column' => 't.date_commande', 'unknown field' => 'bogus', 'nested field' => 'lines', 'payment link' => 'online_payment_url']);

it('refuses invalid paging and filtering arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetOrders::class, $arguments, $message);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'negative limit' => [['limit' => -1], 'limit'],
    'huge limit' => [['limit' => 5000], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'status as a number' => [['status' => 1], 'status'],
    'customer 0' => [['socid' => 0], 'socid'],
    'customer as text' => [['socid' => 'ACME'], 'socid'],
    'customer list' => [['socid' => '1,2'], 'socid'],
    'injected customer' => [['socid' => '1) or (t.rowid:>:0'], 'socid'],
    'sort order' => [['sortorder' => 'random'], 'sortorder'],
    'unknown filter' => [['thirdparty_ids' => '1'], 'Unknown argument(s): thirdparty_ids.'],
    'raw filter' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
