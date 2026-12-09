<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetChartOfAccounts;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['accounting.chartofaccount', 'societe.client.voir']);

    $this->chart = [['pcg_version' => 'PCG-SAMPLE', 'label' => 'Sample chart of accounts']];
    $this->sql->answer = fn(string $sql): array => match (true) {
        str_contains($sql, 'accounting_system') => $this->chart,
        str_contains($sql, 'AS total_count') => [['total_count' => 120]],
        default => [
            ['account_number' => '411000', 'label' => 'Customers', 'labelshort' => '', 'parent_account' => '41', 'pcg_type' => 'THIRDPARTY', 'active' => 1, 'reconcilable' => 1],
            ['account_number' => '4110001', 'label' => 'Customers - sample', 'labelshort' => 'Cust. sample', 'parent_account' => null, 'pcg_type' => 'THIRDPARTY', 'active' => 0, 'reconcilable' => 0],
        ],
    };
});

it('is not available without the chart of accounts right', function () {
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['accounting.mouvements.lire', 'societe.client.voir']);

    DolibarrServer::tool(GetChartOfAccounts::class)->assertNotRegistered();

    expect(app(GetChartOfAccounts::class)->handle(new Request())->isError())->toBeTrue()
        ->and($this->sql->queries)->toBe([]);
});

it('reads the chart CHARTOFACCOUNTS names for the entity, then its active accounts', function () {
    $answer = DolibarrServer::tool(GetChartOfAccounts::class)->assertOk()->json();

    [$chart, $count, $page] = $this->sql->queries;

    expect(preg_replace('/\s+/', ' ', $chart['sql']))->toContain("FROM llx_accounting_system s WHERE s.rowid = ( SELECT c.value FROM llx_const c WHERE c.name = 'CHARTOFACCOUNTS' AND c.entity IN (0, ?) ORDER BY c.entity DESC LIMIT 1 )")
        ->and($chart['bindings'])->toBe([2])
        ->and($count['sql'])->toContain('WHERE aa.entity = ? AND aa.fk_pcg_version = ? AND aa.active = 1')
        ->and($count['bindings'])->toBe([2, 'PCG-SAMPLE'])
        ->and(preg_replace('/\s+/', ' ', $page['sql']))->toContain('LEFT JOIN llx_accounting_account parent ON parent.rowid = aa.account_parent AND parent.entity = aa.entity')
        ->toContain('ORDER BY aa.account_number, aa.rowid LIMIT ? OFFSET ?')
        ->and($page['bindings'])->toBe([2, 'PCG-SAMPLE', 50, 0]);

    expect($answer)->toMatchArray([
        'chart' => ['pcg_version' => 'PCG-SAMPLE', 'label' => 'Sample chart of accounts'],
        'total_count' => 120,
        'page' => 1,
        'count' => 2,
        'has_more' => true,
    ])
        ->and($answer['items'])->toBe([
            ['account' => '411000', 'label' => 'Customers', 'short_label' => null, 'parent_account' => '41', 'type' => 'THIRDPARTY', 'active' => true, 'reconcilable' => true],
            ['account' => '4110001', 'label' => 'Customers - sample', 'short_label' => 'Cust. sample', 'parent_account' => null, 'type' => 'THIRDPARTY', 'active' => false, 'reconcilable' => false],
        ]);
});

it('binds the prefix and the label text literally, and counts disabled accounts on request', function () {
    DolibarrServer::tool(GetChartOfAccounts::class, ['account' => '41_', 'query' => '100%', 'active_only' => false, 'limit' => 10, 'page' => 4])->assertOk();

    $page = $this->sql->queries[2];

    expect($page['sql'])->toContain('WHERE aa.entity = ? AND aa.fk_pcg_version = ? AND aa.account_number LIKE ? AND aa.label LIKE ?')
        ->not->toContain('aa.active = 1')
        ->and($page['bindings'])->toBe([2, 'PCG-SAMPLE', '41\\_%', '%100\\%%', 10, 30]);
});

it('says when no chart of accounts is selected', function () {
    $this->chart = [];

    DolibarrServer::tool(GetChartOfAccounts::class)
        ->assertHasErrors(['No chart of accounts is selected in the Dolibarr accounting setup']);

    expect($this->sql->queries)->toHaveCount(1);
});

it('refuses invalid arguments before querying', function (array $arguments, string $message) {
    DolibarrServer::tool(GetChartOfAccounts::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'empty account' => [['account' => ''], 'account'],
    'flag not boolean' => [['active_only' => 'all'], 'active only'],
    'limit too high' => [['limit' => 101], 'limit'],
    'unknown argument' => [['chart' => 'PCG99-BASE'], 'Unknown argument(s): chart.'],
]);
