<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use Carbon\CarbonImmutable;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToRecord();
});

afterEach(function () {
    $this->deleteLiveRecords();
});

// Records the draft invoice the write tool tests replay: a draft created
// here with a dated service line and a goods line, then deleted.
it('records the draft invoice fixture', function () {
    $customer = $this->liveCustomer();
    $start = CarbonImmutable::parse('2026-01-01', app(DolibarrDates::class)->timezone);
    $id = $this->liveDraftInvoice($customer, [
        ['desc' => 'MCP live test service', 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 11, 'product_type' => 1,
            'date_start' => $start->getTimestamp(), 'date_end' => $start->addYear()->subDay()->getTimestamp()],
        ['desc' => 'MCP live test goods', 'qty' => 1, 'subprice' => 500, 'tva_tx' => 22, 'product_type' => 0],
    ]);

    $this->recordFixtures('invoice', ['draft' => $this->raw->get("invoices/{$id}")]);
});
