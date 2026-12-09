<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\ResponseShaper;
use App\Dolibarr\DolibarrDates;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToRecord();
});

// Records the answers the proposal tool tests replay: the queries of
// get_proposals with its default arguments and with the lines, the detail
// of a validated proposal with two lines or more, and the life of a draft
// created for the purpose: its detail, a line update, the document build,
// the validation, the signature and the conversion to an order. The draft
// and the order are deleted afterwards.
it('records the proposal fixtures', function () {
    $recent = ['sortfield' => 't.rowid', 'sortorder' => 'DESC'];

    $candidates = $this->raw->list('proposals', ['limit' => 200, 'properties' => 'id,status,lines', ...$recent]);
    $chosen = collect($candidates)->first(fn(array $proposal): bool => $proposal['status'] !== 0 && count($proposal['lines']) >= 2);

    expect($chosen)->not->toBeNull('No validated proposal with two lines or more.');

    $detail = $this->raw->get("proposals/{$chosen['id']}");
    $today = app(DolibarrDates::class)->today()->getTimestamp();
    $id = $this->raw->post('proposals', [
        'socid' => (int) $detail['socid'],
        'date' => $today,
        'note_public' => 'MCP live test proposals fixtures',
        'model_pdf' => 'azur',
        'lines' => [
            ['desc' => 'MCP live test line A', 'qty' => 2, 'subprice' => 4567.89, 'tva_tx' => 0],
            ['desc' => 'MCP live test line B', 'qty' => 1, 'subprice' => 3219.71, 'tva_tx' => 0, 'product_type' => 1],
        ],
    ]);
    $orderId = null;

    try {
        $draft = $this->raw->get("proposals/{$id}");
        $line = $draft['lines'][0];
        $lineUpdated = $this->raw->put("proposals/{$id}/lines/{$line['id']}", ['desc' => $line['desc'], 'qty' => 3, 'subprice' => $line['subprice'], 'tva_tx' => $line['tva_tx']]);
        $document = $this->raw->put('documents/builddoc', ['modulepart' => 'propal', 'original_file' => "{$draft['ref']}/{$draft['ref']}.pdf"]);
        $document['content'] = base64_encode('%PDF-1.7');
        $validated = $this->raw->post("proposals/{$id}/validate");
        $signed = $this->raw->post("proposals/{$id}/close", ['status' => 2]);
        $order = $this->raw->post("orders/createfromproposal/{$id}");
        $orderId = $order['id'];
    } finally {
        if ($orderId !== null) {
            $this->raw->delete("orders/{$orderId}");
            fwrite(STDERR, "Live suite: created and deleted order {$orderId}\n");
        }

        $this->raw->delete("proposals/{$id}");
        fwrite(STDERR, "Live suite: created and deleted proposal {$id}\n");
    }

    $this->recordFixtures('proposal', [
        'list' => $this->raw->list('proposals', ['limit' => 3, 'properties' => app(ResponseShaper::class)->properties('proposal'), ...$recent]),
        'list-with-lines' => $this->raw->list('proposals', ['limit' => 3, 'properties' => 'id,ref,total_ttc,lines', ...$recent]),
        'detail' => $detail,
        'draft' => $draft,
        'line-updated' => $lineUpdated,
        'document' => $document,
        'validated' => $validated,
        'signed' => $signed,
        'order' => $order,
    ]);
});
