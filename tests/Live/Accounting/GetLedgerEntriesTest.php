<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetLedgerEntries;
use App\Support\Settings;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
});

/**
 * Every entry of a selection, page after page, with the answer of the
 * first page.
 *
 * @param  array<string, mixed>  $filters
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function getLedgerEntriesAll(array $filters): array
{
    $first = null;
    $entries = [];

    for ($page = 1; ; $page++) {
        $answer = DolibarrServer::tool(GetLedgerEntries::class, [...$filters, 'limit' => 100, 'page' => $page])->assertOk()->json();
        $first ??= $answer;
        array_push($entries, ...$answer['items']);

        if (! $answer['has_more']) {
            return [$first, $entries];
        }
    }
}

/**
 * Month of the most recent ledger entry, as date_from and date_to.
 *
 * @return array{date_from: string, date_to: string}
 */
function getLedgerEntriesLastMonth(): array
{
    $last = DolibarrServer::tool(GetLedgerEntries::class, ['sortorder' => 'DESC', 'limit' => 1])->assertOk()->json();

    expect($last['total_count'])->toBeGreaterThan(0, 'The ledger of the instance is empty.');

    $month = substr($last['items'][0]['doc_date'], 0, 7);

    return ['date_from' => "{$month}-01", 'date_to' => date('Y-m-t', strtotime("{$month}-01"))];
}

it('refuses invalid arguments', function (array $arguments, string $message) {
    $this->callTool(GetLedgerEntries::class, $arguments)->assertHasErrors([$message]);
})->with([
    'date not ISO' => [['date_from' => '01/02/2024'], 'date from'],
    'impossible date' => [['date_to' => '2024-02-30'], 'date to'],
    'period reversed' => [['date_from' => '2024-03-01', 'date_to' => '2024-02-01'], 'The date_to argument must not be before date_from.'],
    'empty account' => [['account' => ''], 'account'],
    'account too long' => [['account' => str_repeat('4', 33)], 'account'],
    'journal not a string' => [['journal' => ['VT']], 'journal'],
    'transaction zero' => [['piece_num' => 0], 'piece num'],
    'transaction not a number' => [['piece_num' => 'abc'], 'piece num'],
    'unknown order' => [['sortorder' => 'RANDOM'], 'The sortorder argument must be one of: ASC, DESC.'],
    'no limit' => [['limit' => 0], 'limit'],
    'limit too high' => [['limit' => 101], 'limit'],
    'page zero' => [['page' => 0], 'page'],
    'unknown argument' => [['validated' => true], 'Unknown argument(s): validated.'],
]);

it('totals the whole selection and pages through it without gap or overlap', function () {
    [$first, $entries] = getLedgerEntriesAll(getLedgerEntriesLastMonth());

    expect($first['total_count'])->toBe(count($entries))
        ->and(count(array_unique(array_column($entries, 'id'))))->toBe(count($entries))
        ->and(round(array_sum(array_column($entries, 'debit')), 2))->toEqualWithDelta($first['total_debit'], 0.01)
        ->and(round(array_sum(array_column($entries, 'credit')), 2))->toEqualWithDelta($first['total_credit'], 0.01)
        ->and($first['balance'])->toEqualWithDelta($first['total_debit'] - $first['total_credit'], 0.01);

    $this->assertOrdered(array_column($entries, 'doc_date'), 'ASC', 'date', 'ledger entries');
});

it('returns every entry in the same shape, with its validation state', function () {
    $answer = $this->callTool(GetLedgerEntries::class, ['limit' => 100])->assertOk()->json();

    expect($answer['count'])->toBe(100)->and($answer['has_more'])->toBeTrue();

    foreach ($answer['items'] as $entry) {
        expect(array_keys($entry))->toBe([
            'id', 'piece_num', 'doc_date', 'journal', 'account', 'account_label', 'subledger_account', 'subledger_label',
            'doc_type', 'doc_ref', 'label', 'debit', 'credit', 'lettering_code', 'validated', 'date_validated',
        ])
            ->and($entry['doc_date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
            ->and($entry['debit'])->toBeNumeric()
            ->and($entry['credit'])->toBeNumeric()
            ->and($entry['validated'])->toBe($entry['date_validated'] !== null);

        $this->assertNoRawTimestamps($entry, 'entry');
    }
});

it('counts validated and unvalidated entries alike', function () {
    $all = $this->callTool(GetLedgerEntries::class, ['limit' => 1])->assertOk()->json()['total_count'];
    $direct = app(SqlGateway::class)->select(
        'SELECT COUNT(*) AS n FROM ' . app(Settings::class)->get(Settings::DB_PREFIX) . 'accounting_bookkeeping WHERE entity = ?',
        [(int) app(Settings::class)->get(Settings::DB_ENTITY)],
    )[0];

    expect($all)->toBe((int) $direct['n']);
});

it('sorts the most recent first on request', function () {
    $answer = $this->callTool(GetLedgerEntries::class, ['sortorder' => 'DESC', 'limit' => 100])->assertOk()->json();

    $this->assertOrdered(array_column($answer['items'], 'doc_date'), 'DESC', 'date', 'ledger entries');
});

it('narrows the selection with each filter', function () {
    $period = getLedgerEntriesLastMonth();
    $sample = $this->callTool(GetLedgerEntries::class, [...$period, 'limit' => 100])->assertOk()->json()['items'];
    $entry = collect($sample)->first(fn(array $entry): bool => $entry['subledger_account'] !== null) ?? $sample[0];
    $account = substr($entry['account'], 0, 3);

    $byAccount = $this->callTool(GetLedgerEntries::class, ['account' => $account, 'limit' => 100])->assertOk()->json();
    expect($byAccount['count'])->toBeGreaterThan(0)
        ->and($byAccount['items'])->each(fn($item) => $item->account->toStartWith($account));

    $byJournal = $this->callTool(GetLedgerEntries::class, ['journal' => $entry['journal'], 'limit' => 100])->assertOk()->json();
    expect($byJournal['count'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($byJournal['items'], 'journal')))->toBe([$entry['journal']]);

    $byPiece = $this->callTool(GetLedgerEntries::class, ['piece_num' => $entry['piece_num']])->assertOk()->json();
    expect($byPiece['count'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($byPiece['items'], 'piece_num')))->toBe([$entry['piece_num']])
        ->and(array_column($byPiece['items'], 'id'))->toContain($entry['id']);

    $both = $this->callTool(GetLedgerEntries::class, [...$period, 'account' => $account])->assertOk()->json();
    expect($both['total_count'])->toBeLessThanOrEqual($byAccount['total_count']);

    if ($entry['subledger_account'] !== null) {
        $bySubledger = $this->callTool(GetLedgerEntries::class, ['subledger_account' => $entry['subledger_account'], 'limit' => 100])->assertOk()->json();
        expect($bySubledger['count'])->toBeGreaterThan(0)
            ->and($bySubledger['items'])->each(fn($item) => $item->subledger_account->toStartWith($entry['subledger_account']));
    }

    $word = collect(preg_split('/\s+/', (string) $entry['label']))->first(fn(string $word): bool => mb_strlen($word) >= 4);

    if ($word !== null) {
        $bySearch = $this->callTool(GetLedgerEntries::class, ['query' => $word, 'limit' => 100])->assertOk()->json();
        expect($bySearch['count'])->toBeGreaterThan(0);

        foreach ($bySearch['items'] as $item) {
            expect(Str::contains(Str::ascii($item['label'] . ' ' . $item['doc_ref']), Str::ascii($word), ignoreCase: true))->toBeTrue();
        }
    }
});

it('takes LIKE wildcards literally', function (string $wildcard) {
    $total = $this->callTool(GetLedgerEntries::class, ['limit' => 1])->assertOk()->json()['total_count'];
    $answer = $this->callTool(GetLedgerEntries::class, ['query' => $wildcard, 'limit' => 100])->assertOk()->json();

    expect($answer['total_count'])->toBeLessThan($total);

    foreach ($answer['items'] as $item) {
        expect(str_contains($item['label'] . $item['doc_ref'], $wildcard))->toBeTrue();
    }

    expect($this->callTool(GetLedgerEntries::class, ['account' => $wildcard])->assertOk()->json()['total_count'])->toBe(0);
})->with(['%', '_', '\\', "' OR '1'='1"]);

it('answers an empty selection and a page past the end with no entries', function () {
    $none = $this->callTool(GetLedgerEntries::class, ['journal' => 'NO SUCH JOURNAL'])->assertOk()->json();
    expect($none)->toMatchArray(['total_count' => 0, 'total_debit' => 0, 'total_credit' => 0, 'balance' => 0, 'count' => 0, 'has_more' => false, 'items' => []]);

    $beyond = $this->callTool(GetLedgerEntries::class, ['page' => 1_000_000, 'limit' => 100])->assertOk()->json();
    expect($beyond['total_count'])->toBeGreaterThan(0)
        ->and($beyond)->toMatchArray(['page' => 1_000_000, 'count' => 0, 'has_more' => false, 'items' => []]);
});

it('says the ledger table is missing instead of failing in SQL', function () {
    app(Settings::class)->set(Settings::DB_PREFIX, 'mcpnone_');

    $this->callTool(GetLedgerEntries::class)
        ->assertHasErrors(['The general ledger table mcpnone_accounting_bookkeeping does not exist in the Dolibarr database']);
});
