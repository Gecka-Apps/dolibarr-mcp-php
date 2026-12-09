<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answer the customer tool tests replay: the query of
// get_customers with its default arguments, on the latest customers whose
// email and town are filled in.
it('records the customer fixtures', function () {
    $this->recordFixtures('customer', [
        'list' => $this->raw->list('thirdparties', [
            'limit' => 3,
            'properties' => app(ResponseShaper::class)->properties('customer'),
            'sqlfilters' => "(t.email:like:'%@%') and (t.town:!=:'') and (t.client:=:1)",
            'sortfield' => 't.rowid',
            'sortorder' => 'DESC',
        ]),
    ]);
});

// Records the answers the search and detail tool tests replay: a page of
// search_customers on a short term, in the standard shape, and the whole
// card of the first customer of that page.
it('records the customer search and detail fixtures', function () {
    $search = $this->raw->list('thirdparties', [
        'limit' => 3,
        'sortfield' => 't.rowid',
        'sortorder' => 'DESC',
        'properties' => app(ResponseShaper::class)->properties('customer:standard'),
        'mode' => 1,
        'sqlfilters' => "((t.nom:like:'%a%') or (t.name_alias:like:'%a%')) and (t.email:like:'%@%')",
    ]);

    $this->recordFixtures('customer', [
        'search' => $search,
        'detail' => $this->raw->get("thirdparties/{$search[0]['id']}"),
    ]);
});
