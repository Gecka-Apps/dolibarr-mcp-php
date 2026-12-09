<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers get_bank_accounts and get_payment_modes replay: the
// open accounts in the summary fields, and the active payment modes.
it('records the bank account and payment mode fixtures', function () {
    $this->recordFixtures('bank_account', [
        'list' => $this->raw->list('bankaccounts', [
            'limit' => 100,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'sqlfilters' => '(t.clos:=:0)',
            'properties' => app(ResponseShaper::class)->properties('bank_account'),
        ]),
    ]);

    $this->recordFixtures('payment_mode', [
        'list' => $this->raw->list('setup/dictionary/payment_types', ['limit' => 100]),
    ]);
});
