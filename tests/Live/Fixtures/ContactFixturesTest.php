<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the contact tool tests replay: the query of
// get_contacts with its default arguments on the first contacts holding an
// email address and a third party, and the whole card of the first one.
it('records the contact fixtures', function () {
    $list = $this->raw->list('contacts', [
        'limit' => 3,
        'properties' => app(ResponseShaper::class)->properties('contact'),
        'sqlfilters' => "(t.email:like:'%@%') and (t.fk_soc:>:0)",
        'sortfield' => 't.rowid',
        'sortorder' => 'ASC',
    ]);

    $this->recordFixtures('contact', [
        'list' => $list,
        'detail' => $this->raw->get("contacts/{$list[0]['id']}"),
    ]);
});
