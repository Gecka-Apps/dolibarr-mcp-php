<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Accounting\GetAccountingJournals;
use Laravel\Mcp\Request;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['accounting.chartofaccount', 'societe.client.voir']);

    $this->sql->rows = [
        ['code' => 'AN', 'label' => 'Opening entries', 'nature' => 9, 'active' => 1],
        ['code' => 'BQ', 'label' => 'Bank', 'nature' => '4', 'active' => 1],
        ['code' => 'CS', 'label' => 'Cash sales', 'nature' => 6, 'active' => 1],
        ['code' => 'ER', 'label' => 'Expense reports', 'nature' => 5, 'active' => 0],
        ['code' => 'XX', 'label' => 'Module journal', 'nature' => 42, 'active' => 1],
    ];
});

it('is not available without the chart of accounts right', function () {
    $this->actAsMcpUser($this->mcpUser(['can_accounting' => true]), ['accounting.mouvements.lire', 'societe.client.voir']);

    DolibarrServer::tool(GetAccountingJournals::class)->assertNotRegistered();

    expect(app(GetAccountingJournals::class)->handle(new Request())->isError())->toBeTrue()
        ->and($this->sql->queries)->toBe([]);
});

it('lists the active journals of the entity with their nature named', function () {
    $answer = DolibarrServer::tool(GetAccountingJournals::class)->assertOk()->json();

    expect(preg_replace('/\s+/', ' ', $this->sql->queries[0]['sql']))->toContain('FROM llx_accounting_journal j WHERE j.entity = ? AND j.active = 1 ORDER BY j.code')
        ->and($this->sql->queries[0]['bindings'])->toBe([2]);

    expect($answer['count'])->toBe(5)
        ->and(array_column($answer['items'], 'nature'))->toBe(['opening_balance', 'bank', 'cash_sales', 'expense_reports', '42'])
        ->and($answer['items'][3])->toBe(['code' => 'ER', 'label' => 'Expense reports', 'nature' => 'expense_reports', 'active' => false]);
});

it('includes the disabled journals on request', function () {
    DolibarrServer::tool(GetAccountingJournals::class, ['active_only' => false])->assertOk();

    expect($this->sql->queries[0]['sql'])->not->toContain('active = 1');
});

it('refuses invalid arguments before querying', function (array $arguments, string $message) {
    DolibarrServer::tool(GetAccountingJournals::class, $arguments)->assertHasErrors([$message]);

    expect($this->sql->queries)->toBe([]);
})->with([
    'flag not boolean' => [['active_only' => 'maybe'], 'active only'],
    'unknown argument' => [['nature' => 'sales'], 'Unknown argument(s): nature.'],
]);
