<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Orders\DeleteOrderLine;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->customer = $this->seedThirdParty();
        $this->order = $this->seedOrder($this->customer, [], [
            ['product_type' => 1, 'qty' => 1, 'subprice' => 1000, 'tva_tx' => 0, 'desc' => 'MCP live test kept', 'date_start' => time()],
            ['product_type' => 1, 'qty' => 2, 'subprice' => 300, 'tva_tx' => 0, 'desc' => 'MCP live test deleted', 'date_start' => time()],
        ]);
    });
    $this->lines = $this->raw->get("orders/{$this->order}")['lines'];
});

afterEach(function () {
    $this->deleteSeeds();
});

it('deletes a line of a draft and echoes it with the new totals', function () {
    $result = $this->callTool(DeleteOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->lines[1]['id']])->assertOk()->json();

    $stored = $this->raw->get("orders/{$this->order}");

    expect(array_column($stored['lines'], 'id'))->toBe([$this->lines[0]['id']])
        ->and((float) $stored['total_ht'])->toBe(1000.0)
        ->and($result['deleted_line'])->toMatchArray(['id' => $this->lines[1]['id'], 'description' => 'MCP live test deleted'])
        ->and(array_diff(array_keys($result['deleted_line']), EntityDefinition::of('order')->lineFields()))->toBe([])
        ->and((float) $result['order']['total_ht'])->toBe(1000.0);

    $this->assertNoRawTimestamps($result, 'result');
});

it('refuses a line of another order, deleting nothing', function () {
    $other = $this->seedOrder($this->customer, [], [['product_type' => 1, 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'desc' => 'Other order line']]);
    $foreign = $this->raw->get("orders/{$other}")['lines'][0];

    $this->callTool(DeleteOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $foreign['id']])
        ->assertHasErrors(["has no line {$foreign['id']}."]);

    expect($this->raw->get("orders/{$other}")['lines'])->toHaveCount(1);
});

it('refuses a line of an order that is not a draft, deleting nothing', function (int $status) {
    $this->raw->put("orders/{$this->order}", ['status' => $status]);

    $this->callTool(DeleteOrderLine::class, ['order_id' => $this->order, 'line_id' => (int) $this->lines[1]['id']])
        ->assertHasErrors(["is not a draft (status {$status})"]);

    expect($this->raw->get("orders/{$this->order}")['lines'])->toHaveCount(2);
})->with([1, 3, -1]);

it('reports an order that does not exist', function () {
    $this->callTool(DeleteOrderLine::class, ['order_id' => 999999999, 'line_id' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses identifiers that are not positive integers', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteOrderLine::class, $arguments, $message);
})->with([
    'no line' => [['order_id' => 1], 'line id'],
    'no order' => [['line_id' => 1], 'order id'],
    'line as text' => [['order_id' => 1, 'line_id' => 'first'], 'line id'],
    'negative order' => [['order_id' => -1, 'line_id' => 1], 'order id'],
]);
