<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Invoices\GetBankAccounts;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('lists every open account and no closed one, in the summary fields', function () {
    $result = $this->callTool(GetBankAccounts::class)->assertOk()->json();
    $all = $this->raw->list('bankaccounts', ['limit' => 100, 'properties' => 'id,clos']);
    $open = array_values(array_column(array_filter($all, fn(array $account): bool => $account['clos'] === '0'), 'id'));

    expect($result['count'])->toBe(count($open))
        ->and(array_column($result['items'], 'id'))->toBe($open);

    foreach ($result['items'] as $account) {
        expect(array_keys($account))->toEqualCanonicalizing(EntityDefinition::of('bank_account')->summary())
            ->and($account['type'])->toBeIn(['0', '1', '2']);
    }
});

it('takes no argument', function (array $arguments) {
    $this->assertRefusedLocally(GetBankAccounts::class, $arguments, 'Unknown argument(s)');
})->with([
    'closed accounts' => [['clos' => 1]],
    'fields' => [['fields' => 'iban']],
    'limit' => [['limit' => 5]],
]);
