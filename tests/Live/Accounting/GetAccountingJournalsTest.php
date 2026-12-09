<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Mcp\Tools\Accounting\GetAccountingJournals;
use App\Mcp\Tools\Accounting\GetLedgerEntries;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->requireLiveDatabase();
});

it('refuses invalid arguments', function (array $arguments, string $message) {
    $this->callTool(GetAccountingJournals::class, $arguments)->assertHasErrors([$message]);
})->with([
    'flag not boolean' => [['active_only' => 'maybe'], 'active only'],
    'unknown argument' => [['limit' => 10], 'Unknown argument(s): limit.'],
]);

it('lists the active journals by code, with a named nature', function () {
    $answer = $this->callTool(GetAccountingJournals::class)->assertOk()->json();
    $codes = array_column($answer['items'], 'code');

    expect($answer['count'])->toBeGreaterThan(0)->toBe(count($answer['items']))
        ->and(count(array_unique($codes)))->toBe(count($codes));

    $this->assertOrdered($codes, 'ASC', 'text', 'journals');

    foreach ($answer['items'] as $journal) {
        expect(array_keys($journal))->toBe(['code', 'label', 'nature', 'active'])
            ->and($journal['active'])->toBeTrue()
            ->and($journal['nature'])->toBeIn(['miscellaneous', 'sales', 'purchases', 'bank', 'expense_reports', 'cash_sales', 'inventory', 'opening_balance']);
    }
});

it('adds the disabled journals on request, and knows every journal of the ledger', function () {
    $active = $this->callTool(GetAccountingJournals::class)->assertOk()->json()['items'];
    $all = $this->callTool(GetAccountingJournals::class, ['active_only' => false])->assertOk()->json()['items'];

    expect(array_column($all, 'code'))->toContain(...array_column($active, 'code'))
        ->and(count($all))->toBeGreaterThanOrEqual(count($active));

    $sql = app(SqlGateway::class);
    $used = array_column($sql->select("SELECT DISTINCT code_journal FROM {$sql->prefix()}accounting_bookkeeping WHERE entity = ?", [$sql->entity()]), 'code_journal');

    foreach ($used as $code) {
        expect(array_column($all, 'code'))->toContain($code);

        $entries = $this->callTool(GetLedgerEntries::class, ['journal' => $code, 'limit' => 1])->assertOk()->json();
        expect($entries['total_count'])->toBeGreaterThan(0);
    }
});
