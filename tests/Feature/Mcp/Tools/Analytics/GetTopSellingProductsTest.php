<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Analytics\GetTopSellingProducts;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Product rows shaped like the aggregate the tool reads, as the driver returns them. */
const TOP_SELLING_PRODUCTS_ROWS = [
    ['id' => 12, 'ref' => 'PRD-0012', 'label' => 'Widget large', 'fk_product_type' => 0, 'qty_sold' => '40', 'nb_invoices' => 9, 'total_ht' => '4000.00000000', 'total_ttc' => '4440.00000000'],
    ['id' => 7, 'ref' => 'SRV-0007', 'label' => 'Installation', 'fk_product_type' => 1, 'qty_sold' => '12.5', 'nb_invoices' => 4, 'total_ht' => '1250.00000000', 'total_ttc' => '1387.50000000'],
    ['id' => 3, 'ref' => 'PRD-0003', 'label' => 'Widget small', 'fk_product_type' => 0, 'qty_sold' => '-2', 'nb_invoices' => 1, 'total_ht' => '-40.00000000', 'total_ttc' => '-44.40000000'],
];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), ['facture.lire', 'societe.client.voir']);

    $this->depositSetting = [];
    $this->sql->rows = TOP_SELLING_PRODUCTS_ROWS;
    $this->sql->answer = fn(string $sql): array => str_contains($sql, 'FACTURE_DEPOSITS_ARE_JUST_PAYMENTS') ? $this->depositSetting : $this->sql->rows;

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 21:00:00', 'UTC'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('is not available without the invoice right or to a restricted user', function (array $rights) {
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), $rights);

    DolibarrServer::tool(GetTopSellingProducts::class)->assertNotRegistered();

    expect(app(GetTopSellingProducts::class)->handle(new Request())->isError())->toBeTrue()
        ->and($this->sql->queries)->toBe([]);
})->with([
    'no invoice right' => [['societe.client.voir']],
    'own third parties only' => [['facture.lire']],
]);

it('ranks the product lines of the invoices the Dolibarr statistics count', function () {
    $top = DolibarrServer::tool(GetTopSellingProducts::class, ['limit' => 2])->assertOk()->json();

    $query = $this->sql->queries[1];
    $sql = preg_replace('/\s+/', ' ', $query['sql']);

    expect($sql)->toContain('SUM(CASE WHEN f.type = 2 THEN -fd.qty ELSE fd.qty END) AS qty_sold')
        ->toStartWith('SELECT STRAIGHT_JOIN ')
        ->toContain('FROM llx_facture f JOIN llx_facturedet fd ON fd.fk_facture = f.rowid JOIN llx_product p ON p.rowid = fd.fk_product')
        ->toContain("WHERE f.entity = ? AND f.fk_statut > 0 AND (f.fk_statut <> 3 OR f.close_code <> 'replaced') AND f.type IN (0, 1, 2, 3, 5) AND f.datef BETWEEN ? AND ?")
        ->toContain('ORDER BY qty_sold DESC, p.rowid LIMIT ?')
        ->not->toContain('categorie_product')
        ->and($query['bindings'])->toBe([2, '2025-12-02', '2026-12-01', 3]);

    expect($top)->toMatchArray([
        'period_months' => 12,
        'from' => '2025-12-02',
        'to' => '2026-12-01',
        'sort_by' => 'quantity',
        'category_id' => null,
        'includes_deposits' => true,
        'count' => 2,
        'has_more' => true,
    ])
        ->and($top['items'])->toEqual([
            ['id' => 12, 'ref' => 'PRD-0012', 'label' => 'Widget large', 'type' => 'product', 'qty_sold' => 40, 'nb_invoices' => 9, 'total_ht' => 4000, 'total_ttc' => 4440],
            ['id' => 7, 'ref' => 'SRV-0007', 'label' => 'Installation', 'type' => 'service', 'qty_sold' => 12.5, 'nb_invoices' => 4, 'total_ht' => 1250, 'total_ttc' => 1387.5],
        ]);
});

it('says when the ranking is complete', function () {
    $top = DolibarrServer::tool(GetTopSellingProducts::class, ['limit' => 3])->assertOk()->json();

    expect($top)->toMatchArray(['count' => 3, 'has_more' => false])
        ->and($top['items'][2])->toMatchArray(['id' => 3, 'qty_sold' => -2, 'total_ht' => -40]);
});

it('ranks by revenue on request', function () {
    DolibarrServer::tool(GetTopSellingProducts::class, ['sort_by' => 'revenue'])->assertOk();

    expect($this->sql->queries[1]['sql'])->toContain('ORDER BY total_ht DESC, p.rowid');
});

it('binds the category and the window', function () {
    $top = DolibarrServer::tool(GetTopSellingProducts::class, ['category_id' => 31, 'period_months' => 3, 'limit' => 5])->assertOk()->json();

    $query = $this->sql->queries[1];

    expect(preg_replace('/\s+/', ' ', $query['sql']))->toContain('AND EXISTS (SELECT 1 FROM llx_categorie_product cp WHERE cp.fk_product = p.rowid AND cp.fk_categorie = ?)')
        ->and($query['bindings'])->toBe([2, '2026-09-02', '2026-12-01', 31, 6])
        ->and($top['category_id'])->toBe(31);
});

it('leaves out deposit invoices when Dolibarr treats deposits as payments', function () {
    $this->depositSetting = [['value' => '1']];

    $top = DolibarrServer::tool(GetTopSellingProducts::class)->assertOk()->json();

    expect($top['includes_deposits'])->toBeFalse()
        ->and($this->sql->queries[1]['sql'])->toContain('f.type IN (0, 1, 2, 5)');
});

it('answers a period without sales with no products', function () {
    $this->sql->rows = [];

    $top = DolibarrServer::tool(GetTopSellingProducts::class)->assertOk()->json();

    expect($top)->toMatchArray(['count' => 0, 'has_more' => false, 'items' => []]);
});

it('refuses invalid arguments before querying', function (array $arguments, string $message) {
    DolibarrServer::tool(GetTopSellingProducts::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'no month' => [['period_months' => 0], 'period months'],
    'unknown ranking' => [['sort_by' => 'margin'], 'The sort_by argument must be one of: quantity, revenue.'],
    'category zero' => [['category_id' => 0], 'category id'],
    'limit too high' => [['limit' => 101], 'limit'],
    'unknown argument' => [['page' => 2], 'Unknown argument(s): page.'],
]);

it('turns an unreachable database into an error result', function () {
    $this->sql->failure = new SqlUnavailableException('Connection refused');

    DolibarrServer::tool(GetTopSellingProducts::class)
        ->assertHasErrors(['The Dolibarr database is not available: Connection refused']);
});
