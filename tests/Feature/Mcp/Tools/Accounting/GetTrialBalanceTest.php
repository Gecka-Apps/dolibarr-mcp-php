<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetTrialBalance;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['accounting.mouvements.lire', 'societe.client.voir']);

    $this->ledgerTable = true;
    $this->totals = ['total_count' => 3, 'total_debit' => '2600.00', 'total_credit' => '2600.00'];
    $this->rows = [
        ['account' => '411000', 'subledger_account' => 'C0042', 'label' => 'Customers', 'debit' => '1110.00000000', 'credit' => '600.00000000'],
        ['account' => '512000', 'subledger_account' => 'C0043', 'label' => 'Bank', 'debit' => '1490.00000000', 'credit' => '0.00000000'],
        ['account' => '706000', 'subledger_account' => 'C0044', 'label' => 'Services sold', 'debit' => '0.00000000', 'credit' => '2000.00000000'],
    ];
    $this->sql->answer = fn(string $sql): array => match (true) {
        str_contains($sql, 'information_schema') => [['found' => $this->ledgerTable ? 1 : 0]],
        str_contains($sql, 'AS total_count') => [$this->totals],
        default => $this->rows,
    };
});

it('is not available without the ledger right', function () {
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['societe.client.voir']);

    DolibarrServer::tool(GetTrialBalance::class)->assertNotRegistered();

    expect(app(GetTrialBalance::class)->handle(new Request())->isError())->toBeTrue()
        ->and($this->sql->queries)->toBe([]);
});

it('totals each account of the entity over the period', function () {
    $answer = DolibarrServer::tool(GetTrialBalance::class, ['date_from' => '2026-01-01', 'date_to' => '2026-12-31', 'account' => '4'])->assertOk()->json();

    [, $totals, $page] = $this->sql->queries;
    $sql = preg_replace('/\s+/', ' ', $page['sql']);

    expect($sql)->toContain('SELECT t.numero_compte AS account, MAX(t.label_compte) AS label, SUM(t.debit) AS debit, SUM(t.credit) AS credit FROM llx_accounting_bookkeeping t')
        ->toContain('WHERE t.entity = ? AND t.doc_date >= ? AND t.doc_date <= ? AND t.numero_compte LIKE ? GROUP BY t.numero_compte ORDER BY t.numero_compte LIMIT ? OFFSET ?')
        ->and($page['bindings'])->toBe([2, '2026-01-01', '2026-12-31', '4%', 50, 0])
        ->and($totals['sql'])->toContain('COUNT(DISTINCT t.numero_compte) AS total_count')
        ->and($totals['bindings'])->toBe([2, '2026-01-01', '2026-12-31', '4%']);

    expect($answer)->toMatchArray(['by_subledger' => false, 'total_count' => 3, 'total_debit' => 2600, 'total_credit' => 2600, 'balance' => 0, 'page' => 1, 'count' => 3, 'has_more' => false])
        ->and($answer['items'])->toEqual([
            ['account' => '411000', 'label' => 'Customers', 'debit' => 1110, 'credit' => 600, 'balance' => 510],
            ['account' => '512000', 'label' => 'Bank', 'debit' => 1490, 'credit' => 0, 'balance' => 1490],
            ['account' => '706000', 'label' => 'Services sold', 'debit' => 0, 'credit' => 2000, 'balance' => -2000],
        ]);
});

it('totals the entries of one journal, bound exactly', function () {
    DolibarrServer::tool(GetTrialBalance::class, ['date_from' => '2026-01-01', 'journal' => ' VT_% '])->assertOk();

    [, $totals, $page] = $this->sql->queries;

    expect(preg_replace('/\s+/', ' ', $page['sql']))->toContain('WHERE t.entity = ? AND t.doc_date >= ? AND t.code_journal = ? GROUP BY t.numero_compte')
        ->and($page['bindings'])->toBe([2, '2026-01-01', 'VT_%', 50, 0])
        ->and($totals['bindings'])->toBe([2, '2026-01-01', 'VT_%']);
});

it('publishes the journal filter of the ledger', function () {
    $tools = DolibarrServer::tools();

    expect($tools->definition('get_trial_balance')['inputSchema']['properties']['journal'])
        ->toBe($tools->definition('get_ledger_entries')['inputSchema']['properties']['journal']);
});

it('breaks the accounts down by subledger account, leaving out entries without one', function () {
    $this->rows = array_slice($this->rows, 0, 2);

    $answer = DolibarrServer::tool(GetTrialBalance::class, ['by_subledger' => true, 'limit' => 2, 'page' => 1])->assertOk()->json();

    [, $totals, $page] = $this->sql->queries;

    expect(preg_replace('/\s+/', ' ', $page['sql']))->toContain("WHERE t.entity = ? AND t.subledger_account IS NOT NULL AND t.subledger_account <> '' GROUP BY t.numero_compte, t.subledger_account ORDER BY t.numero_compte, t.subledger_account")
        ->toContain('MAX(t.subledger_label) AS label')
        ->and($totals['sql'])->toContain('COUNT(DISTINCT t.numero_compte, t.subledger_account) AS total_count')
        ->toContain("t.subledger_account <> ''");

    expect($answer)->toMatchArray(['by_subledger' => true, 'has_more' => true])
        ->and($answer['items'][0])->toEqual(['account' => '411000', 'subledger_account' => 'C0042', 'label' => 'Customers', 'debit' => 1110, 'credit' => 600, 'balance' => 510]);
});

it('says the ledger table is missing instead of querying it', function () {
    $this->ledgerTable = false;

    DolibarrServer::tool(GetTrialBalance::class)
        ->assertHasErrors(['The general ledger table llx_accounting_bookkeeping does not exist']);

    expect($this->sql->queries)->toHaveCount(1);
});

it('refuses invalid arguments before querying', function (array $arguments, string $message) {
    DolibarrServer::tool(GetTrialBalance::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'period reversed' => [['date_from' => '2026-12-31', 'date_to' => '2026-01-01'], 'The date_to argument must not be before date_from.'],
    'grouping not boolean' => [['by_subledger' => 'yes'], 'by subledger'],
    'page zero' => [['page' => 0], 'page'],
    'filter of the ledger only' => [['query' => 'bank'], 'Unknown argument(s): query.'],
    'journal too long' => [['journal' => str_repeat('J', 33)], 'journal'],
]);
