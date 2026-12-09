<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Analytics\GetLowStockProducts;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Product rows shaped like those the tool reads, as the driver returns them. */
const LOW_STOCK_PRODUCTS_ROWS = [
    ['id' => 21, 'ref' => 'PRD-0021', 'label' => 'Cable 2m', 'stock_reel' => '0', 'seuil_stock_alerte' => '10', 'desiredstock' => '25', 'tosell' => 1, 'tobuy' => 1],
    ['id' => 8, 'ref' => 'PRD-0008', 'label' => 'Raw board', 'stock_reel' => '1.5', 'seuil_stock_alerte' => '4', 'desiredstock' => null, 'tosell' => 0, 'tobuy' => 1],
];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), ['produit.lire', 'stock.lire', 'societe.client.voir']);

    $this->total = 7;
    $this->sql->answer = fn(string $sql): array => str_contains($sql, 'AS total_count') ? [['total_count' => $this->total]] : LOW_STOCK_PRODUCTS_ROWS;
});

it('is not available without the product and stock rights', function (array $rights) {
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), $rights);

    DolibarrServer::tool(GetLowStockProducts::class)->assertNotRegistered();

    expect(app(GetLowStockProducts::class)->handle(new Request())->isError())->toBeTrue()
        ->and($this->sql->queries)->toBe([]);
})->with([
    'no stock right' => [['produit.lire', 'societe.client.voir']],
    'no product right' => [['stock.lire', 'societe.client.voir']],
]);

it('sums the stock over the warehouses of the entity and keeps the products below their threshold', function () {
    $answer = DolibarrServer::tool(GetLowStockProducts::class, ['limit' => 2, 'page' => 2])->assertOk()->json();

    [$count, $page] = $this->sql->queries;
    $sql = preg_replace('/\s+/', ' ', $page['sql']);

    expect($sql)->toContain('FROM llx_product p LEFT JOIN ( SELECT ps.fk_product, SUM(ps.reel) AS reel FROM llx_product_stock ps JOIN llx_entrepot e ON e.rowid = ps.fk_entrepot WHERE e.entity = ? GROUP BY ps.fk_product ) s ON s.fk_product = p.rowid')
        ->toContain('WHERE p.entity = ? AND p.fk_product_type = 0 AND p.seuil_stock_alerte > 0 AND COALESCE(s.reel, 0) < p.seuil_stock_alerte')
        ->toContain('ORDER BY COALESCE(s.reel, 0) - p.seuil_stock_alerte, p.ref LIMIT ? OFFSET ?')
        ->and($page['bindings'])->toBe([2, 2, 2, 2])
        ->and($count['sql'])->toStartWith('SELECT COUNT(*) AS total_count FROM llx_product p')
        ->and($count['bindings'])->toBe([2, 2]);

    expect($answer)->toMatchArray(['total_count' => 7, 'page' => 2, 'count' => 2, 'has_more' => true])
        ->and($answer['items'])->toEqual([
            ['id' => 21, 'ref' => 'PRD-0021', 'label' => 'Cable 2m', 'stock_reel' => 0, 'seuil_stock_alerte' => 10, 'desiredstock' => 25, 'tosell' => true, 'tobuy' => true],
            ['id' => 8, 'ref' => 'PRD-0008', 'label' => 'Raw board', 'stock_reel' => 1.5, 'seuil_stock_alerte' => 4, 'desiredstock' => null, 'tosell' => false, 'tobuy' => true],
        ]);
});

it('says when the last page is reached', function () {
    $this->total = 4;

    $answer = DolibarrServer::tool(GetLowStockProducts::class, ['limit' => 2, 'page' => 2])->assertOk()->json();

    expect($answer['has_more'])->toBeFalse();
});

it('refuses invalid arguments before querying', function (array $arguments, string $message) {
    DolibarrServer::tool(GetLowStockProducts::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'no limit' => [['limit' => 0], 'limit'],
    'page zero' => [['page' => 0], 'page'],
    'unknown argument' => [['include_zero_stock' => false], 'Unknown argument(s): include_zero_stock.'],
]);

it('turns an unreachable database into an error result', function () {
    $this->sql->failure = new SqlUnavailableException('Connection refused');

    DolibarrServer::tool(GetLowStockProducts::class)
        ->assertHasErrors(['The Dolibarr database is not available: Connection refused']);
});
