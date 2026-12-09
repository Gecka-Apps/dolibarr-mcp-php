<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Analytics\GetLowStockProducts;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
    $this->createdProducts = [];
});

afterEach(function () {
    foreach ($this->createdProducts ?? [] as $id) {
        $this->raw->delete("products/{$id}");
    }
});

/**
 * Every product the tool lists, page after page.
 *
 * @return array{0: int, 1: list<array<string, mixed>>}
 */
function getLowStockProductsAll(): array
{
    $products = [];

    for ($page = 1; ; $page++) {
        $answer = DolibarrServer::tool(GetLowStockProducts::class, ['limit' => 100, 'page' => $page])->assertOk()->json();
        array_push($products, ...$answer['items']);

        if (! $answer['has_more']) {
            return [$answer['total_count'], $products];
        }
    }
}

it('refuses invalid arguments', function (array $arguments, string $message) {
    $this->callTool(GetLowStockProducts::class, $arguments)->assertHasErrors([$message]);
})->with([
    'no limit' => [['limit' => 0], 'limit'],
    'limit too high' => [['limit' => 101], 'limit'],
    'page zero' => [['page' => 0], 'page'],
    'limit not a number' => [['limit' => 'ten'], 'limit'],
    'flag removed' => [['include_zero_stock' => true], 'Unknown argument(s): include_zero_stock.'],
]);

it('lists a product with a threshold and no stock, and not one without a threshold', function () {
    $suffix = Str::upper(Str::random(8));
    $alerting = $this->raw->post('products', ['ref' => "MCP-LIVE-ANALYTICS-A-{$suffix}", 'label' => 'MCP live test analytics', 'type' => 0, 'status' => 1, 'status_buy' => 1, 'seuil_stock_alerte' => 5, 'desiredstock' => 8]);
    $this->createdProducts[] = (int) $alerting;
    $quiet = $this->raw->post('products', ['ref' => "MCP-LIVE-ANALYTICS-B-{$suffix}", 'label' => 'MCP live test analytics', 'type' => 0, 'status' => 1, 'status_buy' => 1, 'seuil_stock_alerte' => 0]);
    $this->createdProducts[] = (int) $quiet;
    $service = $this->raw->post('products', ['ref' => "MCP-LIVE-ANALYTICS-C-{$suffix}", 'label' => 'MCP live test analytics', 'type' => 1, 'status' => 1, 'status_buy' => 1, 'seuil_stock_alerte' => 5]);
    $this->createdProducts[] = (int) $service;

    [$count, $products] = getLowStockProductsAll();
    $listed = collect($products)->keyBy('id');

    expect($count)->toBe(count($products))
        ->and($listed->has((int) $quiet))->toBeFalse()
        ->and($listed->has((int) $service))->toBeFalse()
        ->and($listed->get((int) $alerting))->toEqual([
            'id' => (int) $alerting,
            'ref' => "MCP-LIVE-ANALYTICS-A-{$suffix}",
            'label' => 'MCP live test analytics',
            'stock_reel' => 0.0,
            'seuil_stock_alerte' => 5.0,
            'desiredstock' => 8.0,
            'tosell' => true,
            'tobuy' => true,
        ]);
});

it('lists exactly the products below their threshold, the largest shortfall first', function () {
    [$count, $products] = getLowStockProductsAll();
    $sql = app(SqlGateway::class);

    $expected = $sql->select(<<<SQL
        SELECT p.rowid, p.seuil_stock_alerte - COALESCE((
            SELECT SUM(ps.reel) FROM {$sql->prefix()}product_stock ps
            JOIN {$sql->prefix()}entrepot e ON e.rowid = ps.fk_entrepot AND e.entity = p.entity
            WHERE ps.fk_product = p.rowid
        ), 0) AS shortfall
        FROM {$sql->prefix()}product p
        WHERE p.entity = ? AND p.fk_product_type = 0 AND p.seuil_stock_alerte > 0
        HAVING shortfall > 0
        SQL, [$sql->entity()]);

    expect($count)->toBe(count($expected))
        ->and(array_column($products, 'id'))->toEqualCanonicalizing(array_map(intval(...), array_column($expected, 'rowid')));

    $shortfalls = array_map(fn(array $product): float => $product['seuil_stock_alerte'] - $product['stock_reel'], $products);
    $this->assertOrdered($shortfalls, 'DESC', 'number', 'shortfalls');

    foreach ($products as $product) {
        expect($product['stock_reel'])->toBeLessThan($product['seuil_stock_alerte']);
    }
});

it('answers a page past the end with no products', function () {
    $answer = $this->callTool(GetLowStockProducts::class, ['page' => 1_000_000])->assertOk()->json();

    expect($answer)->toMatchArray(['page' => 1_000_000, 'count' => 0, 'has_more' => false, 'items' => []]);
});
