<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the user tool tests replay, every property kept so
// the personal and secret fields the tools leave out are in them: a page
// of users and the detail of the first one.
it('records the user fixtures', function () {
    $list = $this->raw->list('users', ['limit' => 3, 'sortfield' => 't.rowid', 'sortorder' => 'ASC']);

    expect($list)->not->toBe([], 'No user to record.');

    $this->recordFixtures('user', [
        'list' => $list,
        'detail' => $this->raw->get("users/{$list[0]['id']}"),
    ]);
});
