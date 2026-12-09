<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetLedgerEntries;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Ledger rows shaped like those the tool reads, as the driver returns them. */
const LEDGER_ENTRIES_ROWS = [
    ['id' => 501, 'piece_num' => 88, 'doc_date' => '2026-03-14', 'journal' => 'VT', 'account' => '411000', 'account_label' => 'Customers', 'subledger_account' => 'C0042', 'subledger_label' => 'Sample customer', 'doc_type' => 'customer_invoice', 'doc_ref' => 'FA2603-0007', 'label' => 'Sample customer - FA2603-0007', 'debit' => '1110.00000000', 'credit' => '0.00000000', 'lettering_code' => 'AB', 'date_validated' => '2026-04-02 09:15:00'],
    ['id' => 502, 'piece_num' => 88, 'doc_date' => '2026-03-14', 'journal' => 'VT', 'account' => '706000', 'account_label' => 'Services sold', 'subledger_account' => '', 'subledger_label' => '', 'doc_type' => 'customer_invoice', 'doc_ref' => 'FA2603-0007', 'label' => 'Sample customer - FA2603-0007', 'debit' => '0.00000000', 'credit' => '1000.00000000', 'lettering_code' => null, 'date_validated' => null],
    ['id' => 503, 'piece_num' => 88, 'doc_date' => '2026-03-14', 'journal' => 'VT', 'account' => '445710', 'account_label' => 'VAT collected', 'subledger_account' => null, 'subledger_label' => null, 'doc_type' => '', 'doc_ref' => 'FA2603-0007', 'label' => 'Sample customer - FA2603-0007', 'debit' => '0.00000000', 'credit' => '110.00000000', 'lettering_code' => '', 'date_validated' => '0000-00-00 00:00:00'],
];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['accounting.mouvements.lire', 'societe.client.voir']);

    $this->ledgerTable = true;
    $this->totals = ['total_count' => 1203, 'total_debit' => '1110.00', 'total_credit' => '1110.00'];
    $this->sql->answer = fn(string $sql): array => match (true) {
        str_contains($sql, 'information_schema') => [['found' => $this->ledgerTable ? 1 : 0]],
        str_contains($sql, 'AS total_count') => [$this->totals],
        default => LEDGER_ENTRIES_ROWS,
    };
});

it('is not available without the ledger right, the accounting permission or the right to see every third party', function (array $permissions, array $rights) {
    $this->actAsMcpUser($this->mcpUser($permissions), $rights);

    DolibarrServer::tool(GetLedgerEntries::class)->assertNotRegistered();

    expect(app(GetLedgerEntries::class)->handle(new Request())->isError())->toBeTrue()
        ->and($this->sql->queries)->toBe([]);
})->with([
    'no ledger right' => [['can_accounting' => true], ['societe.client.voir']],
    'own third parties only' => [['can_accounting' => true], ['accounting.mouvements.lire']],
    'SQL permission only' => [['can_sql' => true], ['accounting.mouvements.lire', 'societe.client.voir']],
]);

it('returns a page of entries with their validation state and the totals of the selection', function () {
    $answer = DolibarrServer::tool(GetLedgerEntries::class)->assertOk()->json();

    expect($answer)->toMatchArray(['total_count' => 1203, 'total_debit' => 1110, 'total_credit' => 1110, 'balance' => 0, 'page' => 1, 'count' => 3, 'has_more' => true])
        ->and($answer['items'][0])->toEqual([
            'id' => 501, 'piece_num' => 88, 'doc_date' => '2026-03-14', 'journal' => 'VT', 'account' => '411000', 'account_label' => 'Customers',
            'subledger_account' => 'C0042', 'subledger_label' => 'Sample customer', 'doc_type' => 'customer_invoice', 'doc_ref' => 'FA2603-0007',
            'label' => 'Sample customer - FA2603-0007', 'debit' => 1110, 'credit' => 0, 'lettering_code' => 'AB',
            'validated' => true, 'date_validated' => '2026-04-02T09:15:00+11:00',
        ])
        ->and($answer['items'][1])->toMatchArray(['subledger_account' => null, 'subledger_label' => null, 'lettering_code' => null, 'validated' => false, 'date_validated' => null])
        ->and($answer['items'][2])->toMatchArray(['doc_type' => null, 'lettering_code' => null, 'validated' => false, 'date_validated' => null]);
});

it('checks the table, then totals and pages the entity without filtering on validation', function () {
    DolibarrServer::tool(GetLedgerEntries::class, ['limit' => 25, 'page' => 3])->assertOk();

    [$table, $totals, $page] = $this->sql->queries;

    expect($table['sql'])->toBe('SELECT COUNT(*) AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?')
        ->and($table['bindings'])->toBe(['llx_accounting_bookkeeping'])
        ->and(preg_replace('/\s+/', ' ', $totals['sql']))->toContain('FROM llx_accounting_bookkeeping t WHERE t.entity = ?')
        ->and($totals['bindings'])->toBe([2])
        ->and(preg_replace('/\s+/', ' ', $page['sql']))->toContain('WHERE t.entity = ? ORDER BY t.doc_date ASC, t.piece_num ASC, t.rowid ASC LIMIT ? OFFSET ?')
        ->not->toContain('date_validated IS')
        ->and($page['bindings'])->toBe([2, 25, 50]);
});

it('binds every filter, with literal prefixes and text', function () {
    DolibarrServer::tool(GetLedgerEntries::class, [
        'date_from' => '2026-01-01',
        'date_to' => '2026-12-31',
        'account' => ' 41_1 ',
        'subledger_account' => 'C%',
        'journal' => 'VT',
        'piece_num' => 88,
        'query' => "50% off 'x'\\",
        'sortorder' => 'DESC',
    ])->assertOk();

    $page = $this->sql->queries[2];

    expect(preg_replace('/\s+/', ' ', $page['sql']))->toContain('WHERE t.entity = ? AND t.doc_date >= ? AND t.doc_date <= ? AND t.numero_compte LIKE ? AND t.subledger_account LIKE ? AND t.code_journal = ? AND t.piece_num = ? AND (t.label_operation LIKE ? OR t.doc_ref LIKE ?) ORDER BY t.doc_date DESC, t.piece_num DESC, t.rowid DESC')
        ->not->toContain('50%')
        ->and($page['bindings'])->toBe([2, '2026-01-01', '2026-12-31', '41\\_1%', 'C\\%%', 'VT', 88, "%50\\% off 'x'\\\\%", "%50\\% off 'x'\\\\%", 50, 0]);
});

it('says when the selection is empty or the page is the last one', function () {
    $this->totals = ['total_count' => 3, 'total_debit' => '1110.00', 'total_credit' => '1110.00'];

    expect(DolibarrServer::tool(GetLedgerEntries::class)->assertOk()->json()['has_more'])->toBeFalse();

    $this->totals = ['total_count' => 0, 'total_debit' => '0.00', 'total_credit' => '0.00'];
    $this->sql->answer = fn(string $sql): array => match (true) {
        str_contains($sql, 'information_schema') => [['found' => 1]],
        str_contains($sql, 'AS total_count') => [$this->totals],
        default => [],
    };

    expect(DolibarrServer::tool(GetLedgerEntries::class)->assertOk()->json())
        ->toMatchArray(['total_count' => 0, 'total_debit' => 0, 'total_credit' => 0, 'balance' => 0, 'count' => 0, 'has_more' => false, 'items' => []]);
});

it('says the ledger table is missing instead of querying it', function () {
    $this->ledgerTable = false;

    DolibarrServer::tool(GetLedgerEntries::class)
        ->assertHasErrors(['The general ledger table llx_accounting_bookkeeping does not exist in the Dolibarr database: the Accounting (double entry) module has never been enabled there']);

    expect($this->sql->queries)->toHaveCount(1);
});

it('refuses invalid arguments before querying', function (array $arguments, string $message) {
    DolibarrServer::tool(GetLedgerEntries::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'date not ISO' => [['date_from' => '14/03/2026'], 'date from'],
    'period reversed' => [['date_from' => '2026-03-02', 'date_to' => '2026-03-01'], 'The date_to argument must not be before date_from.'],
    'empty query' => [['query' => ''], 'query'],
    'search instead of query' => [['search' => 'bank'], 'Unknown argument(s): search.'],
    'transaction zero' => [['piece_num' => 0], 'piece num'],
    'unknown order' => [['sortorder' => 'random'], 'The sortorder argument must be one of: ASC, DESC.'],
    'limit too high' => [['limit' => 101], 'limit'],
    'unknown argument' => [['entity' => 1], 'Unknown argument(s): entity.'],
]);

it('turns an unreachable database into an error result', function () {
    $this->sql->failure = new SqlUnavailableException('Query execution was interrupted (max_statement_time exceeded)');

    DolibarrServer::tool(GetLedgerEntries::class)
        ->assertHasErrors(['The Dolibarr database is not available: Query execution was interrupted (max_statement_time exceeded)']);
});
