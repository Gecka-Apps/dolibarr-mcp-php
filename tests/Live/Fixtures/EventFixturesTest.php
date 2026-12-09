<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the event tool tests replay: the latest invoice
// emails, every property kept so the private note and the recipients are
// in them, and the query of get_events with its default arguments.
it('records the event fixtures', function () {
    $list = $this->raw->list('agendaevents', [
        'limit' => 3,
        'sqlfilters' => "(t.code:=:'AC_BILL_SENTBYMAIL')",
        'sortfield' => 't.datep',
        'sortorder' => 'DESC',
    ]);

    expect($list)->not->toBe([], 'No invoice email event to record.');

    $this->recordFixtures('event', [
        'list' => $list,
        'list-summary' => $this->raw->list('agendaevents', [
            'limit' => 3,
            'properties' => app(ResponseShaper::class)->properties('event'),
            'sortfield' => 't.datep',
            'sortorder' => 'DESC',
        ]),
    ]);
});
