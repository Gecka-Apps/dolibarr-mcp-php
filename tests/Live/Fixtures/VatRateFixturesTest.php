<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answer the VAT rate tool tests replay: the active rates of
// the company's country, as get_vat_rates asks for them by default.
it('records the VAT rate fixtures', function () {
    $this->recordFixtures('vat_rate', [
        'list' => $this->raw->list('setup/dictionary/vat', ['limit' => 100, 'active' => 1]),
    ]);
});
