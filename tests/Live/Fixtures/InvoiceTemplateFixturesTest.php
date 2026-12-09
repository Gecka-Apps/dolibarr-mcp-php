<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the invoice template tool tests replay: the query of
// get_invoice_templates with its default arguments on the latest templates,
// and the detail of the latest template with lines.
it('records the invoice template fixtures', function () {
    $recent = ['sortfield' => 't.rowid', 'sortorder' => 'DESC'];
    $candidates = $this->raw->list('invoices/templates', ['limit' => 50, 'properties' => 'id,lines', ...$recent]);
    $chosen = collect($candidates)->first(fn(array $template): bool => count($template['lines'] ?? []) >= 1);

    expect($chosen)->not->toBeNull('No invoice template with lines.');

    $this->recordFixtures('invoice_template', [
        'list' => $this->raw->list('invoices/templates', ['limit' => 3, 'properties' => app(ResponseShaper::class)->properties('invoice_template'), ...$recent]),
        'detail' => $this->raw->get("invoices/templates/{$chosen['id']}"),
    ]);
});
