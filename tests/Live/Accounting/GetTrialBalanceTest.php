<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetLedgerEntries;
use App\Mcp\Tools\Accounting\GetTrialBalance;
use App\Support\Settings;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
});

/**
 * Every row of a trial balance, page after page, with the answer of the
 * first page.
 *
 * @param  array<string, mixed>  $arguments
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function getTrialBalanceAll(array $arguments): array
{
    $first = null;
    $rows = [];

    for ($page = 1; ; $page++) {
        $answer = DolibarrServer::tool(GetTrialBalance::class, [...$arguments, 'limit' => 100, 'page' => $page])->assertOk()->json();
        $first ??= $answer;
        array_push($rows, ...$answer['items']);

        if (! $answer['has_more']) {
            return [$first, $rows];
        }
    }
}

/**
 * Year of the most recent ledger entry, as date_from and date_to.
 *
 * @return array{date_from: string, date_to: string}
 */
function getTrialBalanceLastYear(): array
{
    $last = DolibarrServer::tool(GetLedgerEntries::class, ['sortorder' => 'DESC', 'limit' => 1])->assertOk()->json();
    $year = substr($last['items'][0]['doc_date'], 0, 4);

    return ['date_from' => "{$year}-01-01", 'date_to' => "{$year}-12-31"];
}

it('refuses invalid arguments', function (array $arguments, string $message) {
    $this->callTool(GetTrialBalance::class, $arguments)->assertHasErrors([$message]);
})->with([
    'date not ISO' => [['date_from' => '2024-1-1'], 'date from'],
    'period reversed' => [['date_from' => '2024-12-31', 'date_to' => '2024-01-01'], 'The date_to argument must not be before date_from.'],
    'empty account' => [['account' => ''], 'account'],
    'grouping not boolean' => [['by_subledger' => 'yes'], 'by subledger'],
    'no limit' => [['limit' => 0], 'limit'],
    'limit too high' => [['limit' => 500], 'limit'],
    'page zero' => [['page' => 0], 'page'],
    'filter of the ledger only' => [['query' => 'bank'], 'Unknown argument(s): query.'],
    'journal not a string' => [['journal' => ['VT']], 'journal'],
    'journal too long' => [['journal' => str_repeat('J', 33)], 'journal'],
]);

it('restricts the rows to the entries of one journal, matched exactly', function () {
    $period = getTrialBalanceLastYear();
    $journal = DolibarrServer::tool(GetLedgerEntries::class, ['date_to' => $period['date_to'], 'sortorder' => 'DESC', 'limit' => 1])->assertOk()->json()['items'][0]['journal'];

    [$first, $rows] = getTrialBalanceAll([...$period, 'journal' => $journal]);
    $ledger = DolibarrServer::tool(GetLedgerEntries::class, [...$period, 'journal' => $journal, 'limit' => 1])->assertOk()->json();

    expect($first['total_count'])->toBe(count($rows))
        ->and($rows)->not->toBe([])
        ->and($first['total_debit'])->toEqualWithDelta($ledger['total_debit'], 0.01)
        ->and($first['total_credit'])->toEqualWithDelta($ledger['total_credit'], 0.01);

    foreach (array_slice($rows, 0, 5) as $row) {
        $entries = DolibarrServer::tool(GetLedgerEntries::class, [...$period, 'journal' => $journal, 'account' => $row['account'], 'limit' => 1])->assertOk()->json();
        $account = $this->callTool(GetTrialBalance::class, [...$period, 'journal' => $journal, 'account' => $row['account'], 'limit' => 100])->assertOk()->json();

        expect($account['total_debit'])->toEqualWithDelta($entries['total_debit'], 0.01)
            ->and($account['total_credit'])->toEqualWithDelta($entries['total_credit'], 0.01);
    }

    foreach ([substr($journal, 0, -1), "{$journal}%", '%', '_', 'NO SUCH JOURNAL'] as $other) {
        if ($other === '') {
            continue;
        }

        expect($this->callTool(GetTrialBalance::class, [...$period, 'journal' => $other])->assertOk()->json()['total_count'])->toBe(0, "Journal [{$other}].");
    }
});

it('adds its rows up to the totals of the ledger over the same period', function (bool $bySubledger) {
    $period = getTrialBalanceLastYear();
    [$first, $rows] = getTrialBalanceAll([...$period, 'by_subledger' => $bySubledger]);
    $keys = array_map(fn(array $row): string => $row['account'] . '|' . ($row['subledger_account'] ?? ''), $rows);

    expect($first['by_subledger'])->toBe($bySubledger)
        ->and($first['total_count'])->toBe(count($rows))
        ->and(count(array_unique($keys)))->toBe(count($rows))
        ->and(round(array_sum(array_column($rows, 'debit')), 2))->toEqualWithDelta($first['total_debit'], 0.05)
        ->and(round(array_sum(array_column($rows, 'credit')), 2))->toEqualWithDelta($first['total_credit'], 0.05)
        ->and($first['balance'])->toEqualWithDelta($first['total_debit'] - $first['total_credit'], 0.01);

    foreach ($rows as $row) {
        expect($row['balance'])->toEqualWithDelta($row['debit'] - $row['credit'], 0.01);
    }

    $this->assertOrdered($keys, 'ASC', 'text', 'trial balance rows');

    $ledger = DolibarrServer::tool(GetLedgerEntries::class, [...$period, 'limit' => 1])->assertOk()->json();

    if (! $bySubledger) {
        expect($first['total_debit'])->toEqualWithDelta($ledger['total_debit'], 0.01)
            ->and($first['total_credit'])->toEqualWithDelta($ledger['total_credit'], 0.01);
    } else {
        expect($first['total_debit'])->toBeLessThanOrEqual($ledger['total_debit'] + 0.01);
    }
})->with(['by account' => false, 'by subledger account' => true]);

it('balances debits and credits each year, unless a transaction of that year is unbalanced', function () {
    $first = DolibarrServer::tool(GetLedgerEntries::class, ['limit' => 1])->assertOk()->json()['items'][0]['doc_date'];
    $last = getTrialBalanceLastYear()['date_to'];
    $sql = app(SqlGateway::class);

    for ($year = (int) substr($first, 0, 4); $year <= (int) substr($last, 0, 4); $year++) {
        $balance = $this->callTool(GetTrialBalance::class, ['date_from' => "{$year}-01-01", 'date_to' => "{$year}-12-31", 'limit' => 1])->assertOk()->json();

        $unbalanced = (float) $sql->select(<<<SQL
            SELECT COALESCE(SUM(d), 0) AS gap FROM (
                SELECT ROUND(SUM(debit) - SUM(credit), 2) AS d
                FROM {$sql->prefix()}accounting_bookkeeping
                WHERE entity = ? AND doc_date BETWEEN ? AND ?
                GROUP BY piece_num
            ) pieces
            SQL, [$sql->entity(), "{$year}-01-01", "{$year}-12-31"])[0]['gap'];

        expect($balance['balance'])->toEqualWithDelta($unbalanced, 0.05, "Trial balance of {$year}.");
    }
});

it('gives each account the totals of its own ledger entries', function () {
    $period = getTrialBalanceLastYear();
    [, $rows] = getTrialBalanceAll($period);
    $accounts = array_column($rows, 'account');

    // An account no other account extends, so that its number as a prefix selects it alone.
    $alone = array_values(array_filter($rows, fn(array $row): bool => count(array_filter($accounts, fn(string $other): bool => str_starts_with($other, $row['account']))) === 1));

    expect($alone)->not->toBe([]);

    foreach (array_slice($alone, 0, 5) as $row) {
        $ledger = DolibarrServer::tool(GetLedgerEntries::class, [...$period, 'account' => $row['account'], 'limit' => 1])->assertOk()->json();

        expect($ledger['total_debit'])->toEqualWithDelta($row['debit'], 0.01)
            ->and($ledger['total_credit'])->toEqualWithDelta($row['credit'], 0.01);
    }
});

it('restricts the rows to an account prefix', function () {
    $answer = $this->callTool(GetTrialBalance::class, ['account' => '4', 'limit' => 100])->assertOk()->json();

    expect($answer['count'])->toBeGreaterThan(0)
        ->and($answer['items'])->each(fn($row) => $row->account->toStartWith('4'));
});

it('answers an empty period and a page past the end with no rows', function () {
    $none = $this->callTool(GetTrialBalance::class, ['date_from' => '1990-01-01', 'date_to' => '1990-12-31'])->assertOk()->json();
    expect($none)->toMatchArray(['total_count' => 0, 'total_debit' => 0, 'total_credit' => 0, 'count' => 0, 'has_more' => false, 'items' => []]);

    $beyond = $this->callTool(GetTrialBalance::class, ['page' => 100_000])->assertOk()->json();
    expect($beyond['total_count'])->toBeGreaterThan(0)
        ->and($beyond)->toMatchArray(['count' => 0, 'has_more' => false, 'items' => []]);
});

it('says the ledger table is missing instead of failing in SQL', function () {
    app(Settings::class)->set(Settings::DB_PREFIX, 'mcpnone_');

    $this->callTool(GetTrialBalance::class)
        ->assertHasErrors(['The general ledger table mcpnone_accounting_bookkeeping does not exist in the Dolibarr database']);
});
