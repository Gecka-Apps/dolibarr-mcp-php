<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetChartOfAccounts;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
});

/**
 * Version code of the chart CHARTOFACCOUNTS names, read without the tool,
 * or null when the setting names no existing chart.
 */
function getChartOfAccountsInUse(): ?string
{
    $sql = app(SqlGateway::class);
    $value = $sql->select("SELECT value FROM {$sql->prefix()}const WHERE name = 'CHARTOFACCOUNTS' AND entity IN (0, ?) ORDER BY entity DESC LIMIT 1", [$sql->entity()])[0]['value'] ?? null;

    if ($value === null) {
        return null;
    }

    return $sql->select("SELECT pcg_version FROM {$sql->prefix()}accounting_system WHERE rowid = ?", [(int) $value])[0]['pcg_version'] ?? null;
}

/**
 * Skip the test when no chart of accounts is selected on the instance.
 */
function getChartOfAccountsRequired(): string
{
    $chart = getChartOfAccountsInUse();

    if ($chart === null) {
        test()->markTestSkipped('No chart of accounts is selected on this instance.');
    }

    return $chart;
}

it('refuses invalid arguments', function (array $arguments, string $message) {
    $this->callTool(GetChartOfAccounts::class, $arguments)->assertHasErrors([$message]);
})->with([
    'empty account' => [['account' => ''], 'account'],
    'account too long' => [['account' => str_repeat('1', 33)], 'account'],
    'query not a string' => [['query' => 12], 'query'],
    'search instead of query' => [['search' => 'bank'], 'Unknown argument(s): search.'],
    'flag not boolean' => [['active_only' => 'all'], 'active only'],
    'no limit' => [['limit' => 0], 'limit'],
    'limit too high' => [['limit' => 1000], 'limit'],
    'page zero' => [['page' => 0], 'page'],
    'unknown argument' => [['chart' => 'PCG99-BASE'], 'Unknown argument(s): chart.'],
]);

it('reads the chart the accounting setup selects, or says none is', function () {
    $chart = getChartOfAccountsInUse();
    $response = $this->callTool(GetChartOfAccounts::class);

    if ($chart === null) {
        $response->assertHasErrors(['No chart of accounts is selected in the Dolibarr accounting setup']);

        return;
    }

    $sql = app(SqlGateway::class);
    $active = (int) $sql->select("SELECT COUNT(*) AS n FROM {$sql->prefix()}accounting_account WHERE entity = ? AND fk_pcg_version = ? AND active = 1", [$sql->entity(), $chart])[0]['n'];
    $answer = $response->assertOk()->json();

    expect($answer['chart']['pcg_version'])->toBe($chart)
        ->and($answer['total_count'])->toBe($active)
        ->and($answer['count'])->toBe(min(50, $active))
        ->and($answer['has_more'])->toBe($active > 50);

    foreach ($answer['items'] as $account) {
        expect(array_keys($account))->toBe(['account', 'label', 'short_label', 'parent_account', 'type', 'active', 'reconcilable'])
            ->and($account['active'])->toBeTrue();
    }
});

it('pages through the accounts in account order without gap or overlap', function () {
    getChartOfAccountsRequired();
    $accounts = [];

    for ($page = 1; ; $page++) {
        $answer = DolibarrServer::tool(GetChartOfAccounts::class, ['limit' => 100, 'page' => $page])->assertOk()->json();
        array_push($accounts, ...array_column($answer['items'], 'account'));

        if (! $answer['has_more']) {
            break;
        }
    }

    expect(count($accounts))->toBe($answer['total_count']);
    $this->assertOrdered($accounts, 'ASC', 'text', 'accounts');
});

it('counts disabled accounts only on request', function () {
    getChartOfAccountsRequired();

    $active = $this->callTool(GetChartOfAccounts::class, ['limit' => 1])->assertOk()->json()['total_count'];
    $all = $this->callTool(GetChartOfAccounts::class, ['active_only' => false, 'limit' => 1])->assertOk()->json()['total_count'];

    expect($all)->toBeGreaterThanOrEqual($active);
});

it('filters on an account prefix and on label text, both literal', function () {
    getChartOfAccountsRequired();

    $byPrefix = $this->callTool(GetChartOfAccounts::class, ['account' => '41', 'limit' => 100])->assertOk()->json();
    expect($byPrefix['count'])->toBeGreaterThan(0)
        ->and($byPrefix['items'])->each(fn($account) => $account->account->toStartWith('41'));

    $word = collect(preg_split('/\s+/', (string) $byPrefix['items'][0]['label']))->first(fn(string $word): bool => mb_strlen($word) >= 4);
    $bySearch = $this->callTool(GetChartOfAccounts::class, ['query' => $word, 'limit' => 100])->assertOk()->json();
    expect($bySearch['count'])->toBeGreaterThan(0);

    foreach ($bySearch['items'] as $account) {
        expect(Str::contains(Str::ascii($account['label']), Str::ascii($word), ignoreCase: true))->toBeTrue();
    }

    foreach (['%', '_'] as $wildcard) {
        expect($this->callTool(GetChartOfAccounts::class, ['account' => $wildcard])->assertOk()->json()['total_count'])->toBe(0);
    }

    $none = $this->callTool(GetChartOfAccounts::class, ['query' => 'no such account label at all'])->assertOk()->json();
    expect($none)->toMatchArray(['total_count' => 0, 'count' => 0, 'has_more' => false, 'items' => []]);
});

it('names parent accounts that belong to the chart', function () {
    $chart = getChartOfAccountsRequired();
    $answer = $this->callTool(GetChartOfAccounts::class, ['active_only' => false, 'limit' => 100])->assertOk()->json();
    $sql = app(SqlGateway::class);

    foreach (array_filter(array_column($answer['items'], 'parent_account')) as $parent) {
        expect((int) $sql->select("SELECT COUNT(*) AS n FROM {$sql->prefix()}accounting_account WHERE entity = ? AND account_number = ?", [$sql->entity(), $parent])[0]['n'])
            ->toBeGreaterThan(0, "Parent account {$parent} of chart {$chart}.");
    }
});
