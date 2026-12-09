<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Analytics\GetSalesSummary;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), ['facture.lire', 'societe.client.voir']);

    // Value of FACTURE_DEPOSITS_ARE_JUST_PAYMENTS, unset by default.
    $this->depositSetting = [];
    $this->sql->answer = fn(string $sql): array => str_contains($sql, 'FACTURE_DEPOSITS_ARE_JUST_PAYMENTS') ? $this->depositSetting : $this->sql->rows;

    // Still November in UTC, already December on the Dolibarr server.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 21:00:00', 'UTC'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('is not available to a user restricted to their own third parties', function (bool $admin) {
    $this->actAsMcpUser($this->mcpUser(['can_sql' => true]), ['facture.lire'], admin: $admin);

    DolibarrServer::tool(GetSalesSummary::class)->assertNotRegistered();

    $response = app(GetSalesSummary::class)->handle(new Request());

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('is not available to the current user')
        ->and($this->sql->queries)->toBe([]);
})->with(['user' => false, 'Dolibarr administrator' => true]);

it('lists every month of the last year up to today on the Dolibarr server, with zeros and partial periods', function () {
    $this->sql->rows = [
        ['period' => '2026-11', 'nb_invoices' => 3, 'nb_customers' => 2, 'total_ht' => '300.00', 'total_tva' => '33.00', 'total_ttc' => '333.00'],
        ['period' => '2025-12', 'nb_invoices' => 1, 'nb_customers' => 1, 'total_ht' => '-50.00', 'total_tva' => '0.00', 'total_ttc' => '-50.00'],
    ];

    $summary = DolibarrServer::tool(GetSalesSummary::class)->assertOk()->json();

    $query = $this->sql->queries[1];

    expect($query['bindings'])->toBe([2, '2025-12-02', '2026-12-01'])
        ->and($query['sql'])->toContain("DATE_FORMAT(f.datef, '%Y-%m') AS period")
        ->toContain('FROM llx_facture f')
        ->toContain('f.entity = ?')
        ->toContain('f.fk_statut > 0')
        ->toContain('f.datef BETWEEN ? AND ?')
        ->toContain('GROUP BY period');

    expect($summary)->toMatchArray(['period_months' => 12, 'group_by' => 'month', 'from' => '2025-12-02', 'to' => '2026-12-01', 'includes_deposits' => true, 'count' => 13])
        ->and(array_column($summary['items'], 'period'))->toBe([
            '2026-12', '2026-11', '2026-10', '2026-09', '2026-08', '2026-07', '2026-06',
            '2026-05', '2026-04', '2026-03', '2026-02', '2026-01', '2025-12',
        ])
        ->and(array_column($summary['items'], 'partial'))->toBe([true, ...array_fill(0, 11, false), true])
        ->and($summary['items'][0])->toEqual(['period' => '2026-12', 'partial' => true, 'nb_invoices' => 0, 'nb_customers' => 0, 'total_ht' => 0, 'total_tva' => 0, 'total_ttc' => 0])
        ->and($summary['items'][1])->toEqual(['period' => '2026-11', 'partial' => false, 'nb_invoices' => 3, 'nb_customers' => 2, 'total_ht' => 300, 'total_tva' => 33, 'total_ttc' => 333])
        ->and($summary['items'][12]['total_ttc'])->toEqual(-50);

    DolibarrServer::tool(GetSalesSummary::class)->assertSee('{"period":"2026-12","partial":true,"nb_invoices":0,"nb_customers":0,"total_ht":0,"total_tva":0,"total_ttc":0}');
});

it('selects invoices with the conditions of the Dolibarr statistics, and says so', function () {
    DolibarrServer::tool(GetSalesSummary::class)->assertOk();

    $sql = preg_replace('/\s+/', ' ', $this->sql->queries[1]['sql']);

    expect($sql)->toContain("WHERE f.entity = ? AND f.fk_statut > 0 AND (f.fk_statut <> 3 OR f.close_code <> 'replaced') AND f.type IN (0, 1, 2, 3, 5) AND f.datef BETWEEN ? AND ?")
        ->and(substr_count($sql, 'close_code'))->toBe(1);

    expect(app(GetSalesSummary::class)->description())
        ->toContain('invoices abandoned because another invoice replaced them left out')
        ->toContain('credit notes (negative amounts)')
        ->toContain('Proforma invoices are left out');
});

it('reads the deposit setting of the entity, which overrides the shared one', function () {
    DolibarrServer::tool(GetSalesSummary::class)->assertOk();

    $query = $this->sql->queries[0];

    expect(preg_replace('/\s+/', ' ', $query['sql']))->toContain("FROM llx_const c WHERE c.name = 'FACTURE_DEPOSITS_ARE_JUST_PAYMENTS' AND c.entity IN (0, ?) ORDER BY c.entity DESC LIMIT 1")
        ->and($query['bindings'])->toBe([2]);
});

it('leaves out deposit invoices when Dolibarr treats deposits as payments', function (string $value, bool $included) {
    $this->depositSetting = [['value' => $value]];

    $summary = DolibarrServer::tool(GetSalesSummary::class)->assertOk()->json();

    expect($summary['includes_deposits'])->toBe($included)
        ->and($this->sql->queries[1]['sql'])->toContain($included ? 'f.type IN (0, 1, 2, 3, 5)' : 'f.type IN (0, 1, 2, 5)');
})->with([
    'set' => ['1', false],
    'any other text' => ['yes', false],
    'zero' => ['0', true],
    'empty' => ['', true],
]);

it('flags the years the window cuts', function () {
    $this->sql->rows = [['period' => '2023', 'nb_invoices' => 5, 'nb_customers' => 2, 'total_ht' => '500.00', 'total_tva' => '0.00', 'total_ttc' => '500.00']];

    $summary = DolibarrServer::tool(GetSalesSummary::class, ['period_months' => 36, 'group_by' => 'year'])->assertOk()->json();

    expect($this->sql->queries[1]['bindings'])->toBe([2, '2023-12-02', '2026-12-01'])
        ->and($this->sql->queries[1]['sql'])->toContain("DATE_FORMAT(f.datef, '%Y') AS period")
        ->and(array_map(fn(array $period): array => [$period['period'], $period['partial'], $period['nb_invoices']], $summary['items']))->toBe([
            ['2026', true, 0],
            ['2025', false, 0],
            ['2024', false, 0],
            ['2023', true, 5],
        ]);
});

it('marks no period partial when the window covers whole months', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 12:00:00', 'Pacific/Noumea'));

    $summary = DolibarrServer::tool(GetSalesSummary::class, ['period_months' => 3])->assertOk()->json();

    expect($summary)->toMatchArray(['from' => '2026-10-01', 'to' => '2026-12-31', 'count' => 3])
        ->and(array_column($summary['items'], 'partial'))->toBe([false, false, false]);
});

it('refuses arguments out of bounds', function (array $arguments, string $message) {
    DolibarrServer::tool(GetSalesSummary::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'no month' => [['period_months' => 0], 'period months'],
    'too many months' => [['period_months' => 241], 'period months'],
    'unknown grouping' => [['group_by' => 'week'], 'The group_by argument must be one of: month, year.'],
]);

it('turns an unreachable database into an error result', function () {
    $this->sql->failure = new SqlUnavailableException('Connection refused');

    DolibarrServer::tool(GetSalesSummary::class)
        ->assertHasErrors(['The Dolibarr database is not available: Connection refused']);
});
