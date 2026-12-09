<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Invoices\GetInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

/** Sortable invoice fields holding text. */
const LIVE_INVOICE_TEXT_FIELDS = ['ref', 'ref_ext', 'ref_client'];

/** Invoice status code of each value of the status filter. */
const LIVE_INVOICE_STATUSES = ['draft' => '0', 'unpaid' => '1', 'paid' => '2', 'cancelled' => '3'];

it('returns a page of invoices in the summary shape, with calendar dates', function () {
    $page = $this->callTool(GetInvoices::class)->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $invoice) {
        expect(array_diff(array_keys($invoice), EntityDefinition::of('invoice')->summary()))->toBe([])
            ->and($invoice['date'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        $this->assertNoRawTimestamps($invoice, 'invoice');
    }
});

it('writes the dates of the configured zone, which matches Dolibarr', function () {
    $dateFields = array_keys(array_filter(EntityDefinition::of('invoice')->dates(), fn(string $kind): bool => $kind === DolibarrDates::DATE));
    $raw = $this->raw->list('invoices', ['limit' => 50, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => implode(',', ['id', ...$dateFields])]);

    expect($raw)->not->toBe([]);

    foreach ($raw as $invoice) {
        $this->assertConfiguredZoneMatches($invoice, $dateFields);
    }
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetInvoices::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_INVOICE_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('invoice')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "invoices by {$field}");
})->with(fn(): array => EntityDefinition::of('invoice')->sortFields())->with(['ASC', 'DESC']);

it('filters on every status', function (string $status) {
    $page = $this->callTool(GetInvoices::class, ['status' => $status, 'limit' => 50, 'fields' => 'id,status'])->assertOk()->json();

    expect(array_values(array_unique(array_column($page['items'], 'status'))))->toBeIn([[], [LIVE_INVOICE_STATUSES[$status]]]);
})->with(array_keys(LIVE_INVOICE_STATUSES));

it('refuses a status the invoice API does not know', function (mixed $status) {
    $this->assertRefusedLocally(GetInvoices::class, ['status' => $status], 'The status argument must be one of: draft, unpaid, paid, cancelled.');
})->with(['bogus', 'Paid', 'validated']);

it('refuses what Dolibarr cannot sort by, listing the accepted fields', function (string $sortfield) {
    $this->assertRefusedLocally(GetInvoices::class, ['sortfield' => $sortfield], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('invoice')->sortFields()) . '.');
})->with(['SQL column' => 't.datef', 'unknown field' => 'bogus', 'nested field' => 'lines']);

it('refuses invalid paging and filtering arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetInvoices::class, $arguments, $message);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'negative limit' => [['limit' => -1], 'limit'],
    'huge limit' => [['limit' => 5000], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'status as a number' => [['status' => 2], 'status'],
    'unknown filter' => [['socid' => 12], 'Unknown argument(s): socid.'],
]);

it('returns an empty page past the last one', function () {
    $this->callTool(GetInvoices::class, ['page' => 99999, 'status' => 'paid'])
        ->assertOk()
        ->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('returns the lines reduced to the line fields when asked for them', function () {
    $page = $this->callTool(GetInvoices::class, ['limit' => 20, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,ref,total_ttc,lines'])
        ->assertOk()
        ->json();

    $lines = array_merge(...array_column($page['items'], 'lines'));

    expect($lines)->not->toBe([]);

    foreach ($page['items'] as $invoice) {
        expect(array_keys($invoice))->toEqualCanonicalizing(['id', 'ref', 'total_ttc', 'lines']);
    }

    foreach ($lines as $line) {
        expect(array_diff(array_keys($line), EntityDefinition::of('invoice')->lineFields()))->toBe([]);
        $this->assertNoRawTimestamps($line, 'line');
    }
});

it('refuses the fields Dolibarr does not return, even with the lines, naming them', function () {
    $this->callTool(GetInvoices::class, ['limit' => 5, 'fields' => 'id,ref,lines,line_count,status'])
        ->assertHasErrors(['Unknown field(s): line_count.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('keeps a requested field that is empty on every invoice of the page', function () {
    $raw = $this->raw->list('invoices', ['limit' => 10, 'sortfield' => 't.rowid', 'sortorder' => 'DESC']);
    $empty = array_values(array_filter(
        array_keys($raw[0] ?? []),
        fn(string $field): bool => collect($raw)->every(fn(array $invoice): bool => array_key_exists($field, $invoice) && $invoice[$field] === null),
    ));

    expect($empty)->not->toBe([]);

    $page = $this->callTool(GetInvoices::class, ['limit' => 10, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,' . implode(',', $empty)])->assertOk()->json();

    foreach ($page['items'] as $invoice) {
        expect(array_keys($invoice))->toEqualCanonicalizing(['id', ...$empty])
            ->and(array_unique(array_values(array_diff_key($invoice, ['id' => true]))))->toBe([null]);
    }
});

it('returns the payment link only when it is named', function () {
    $named = $this->callTool(GetInvoices::class, ['limit' => 2, 'fields' => 'id,online_payment_url'])->assertOk()->json();
    $default = $this->callTool(GetInvoices::class, ['limit' => 2])->assertOk()->json();

    expect($named['items'][0])->toHaveKey('online_payment_url')
        ->and($default['items'][0])->not->toHaveKey('online_payment_url');
});
