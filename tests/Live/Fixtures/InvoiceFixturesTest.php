<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the invoice tool tests replay: the queries of
// get_invoices with its default arguments and with the lines, on the
// latest invoices, and the detail of a validated invoice with two lines or
// more, one of them dated if possible.
it('records the invoice fixtures', function () {
    $recent = ['sortfield' => 't.rowid', 'sortorder' => 'DESC'];

    $candidates = $this->raw->list('invoices', ['limit' => 200, 'properties' => 'id,status,lines', ...$recent]);
    $chosen = collect($candidates)
        ->filter(fn(array $invoice): bool => $invoice['status'] !== '0' && count($invoice['lines']) >= 2)
        ->sortByDesc(fn(array $invoice): bool => collect($invoice['lines'])->contains(fn(array $line): bool => ! in_array($line['date_start'], [null, ''], true)))
        ->first();

    expect($chosen)->not->toBeNull('No validated invoice with two lines or more.');

    $this->recordFixtures('invoice', [
        'list' => $this->raw->list('invoices', ['limit' => 3, 'properties' => app(ResponseShaper::class)->properties('invoice'), ...$recent]),
        'list-with-lines' => $this->raw->list('invoices', ['limit' => 3, 'properties' => 'id,ref,total_ttc,lines', ...$recent]),
        'detail' => $this->raw->get("invoices/{$chosen['id']}"),
    ]);
});
