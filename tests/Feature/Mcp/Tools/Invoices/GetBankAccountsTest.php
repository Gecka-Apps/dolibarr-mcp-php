<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetBankAccounts;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['banque.lire']);
    $this->dolibarr->respond('GET', 'bankaccounts', $this->dolibarrFixture('bank_account/list'));
});

it('lists the open accounts in the summary fields', function () {
    $result = DolibarrServer::tool(GetBankAccounts::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'bankaccounts',
        'data' => [
            'limit' => 100,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'sqlfilters' => '(t.clos:=:0)',
            'properties' => 'id,ref,label,type,currency_code',
        ],
    ]])
        ->and($result['count'])->toBe(4)
        ->and($result['items'][0])->toBe(['id' => '1', 'ref' => 'REF-0001', 'label' => 'Label 1', 'type' => '1', 'currency_code' => 'XPF']);
});

it('keeps only the summary fields of a full answer', function () {
    $this->dolibarr->respond('GET', 'bankaccounts', [['id' => '1', 'ref' => 'BCI', 'label' => 'Main', 'type' => '1', 'currency_code' => 'XPF', 'iban' => 'FR76', 'bic' => 'BCINNCNN', 'balance' => 1000]]);

    expect(DolibarrServer::tool(GetBankAccounts::class)->json()['items'][0])->toBe(['id' => '1', 'ref' => 'BCI', 'label' => 'Main', 'type' => '1', 'currency_code' => 'XPF']);
});

it('returns an empty list when no account is open', function () {
    $this->dolibarr->respond('GET', 'bankaccounts', []);

    DolibarrServer::tool(GetBankAccounts::class)->assertSee('{"count":0,"items":[]}');
});

it('takes no argument', function () {
    DolibarrServer::tool(GetBankAccounts::class, ['limit' => 5])->assertHasErrors(['Unknown argument(s): limit.']);

    expect($this->dolibarr->calls)->toBe([]);
});
