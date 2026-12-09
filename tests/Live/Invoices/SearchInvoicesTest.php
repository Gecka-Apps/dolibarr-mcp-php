<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Tools\Invoices\SearchInvoices;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    // The customer of the latest invoice, which has at least one.
    $latest = $this->raw->list('invoices', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'socid']);
    $this->customerId = (int) ($latest[0]['socid'] ?? 0);

    if ($this->customerId === 0) {
        $this->markTestSkipped('The instance has no invoice.');
    }
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('returns only the invoices of the customer, in the standard shape', function () {
    $page = $this->callTool(SearchInvoices::class, ['socid' => $this->customerId, 'limit' => 50])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($page['items'], 'socid')))->toBe([(string) $this->customerId])
        ->and($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => "(t.fk_soc:=:{$this->customerId})"])->not->toHaveKey('thirdparty_ids');

    foreach ($page['items'] as $invoice) {
        expect(array_diff(array_keys($invoice), EntityDefinition::of('invoice')->standard()))->toBe([])
            ->and($invoice)->not->toHaveKey('online_payment_url');

        foreach ($invoice['lines'] as $line) {
            expect(array_diff(array_keys($line), EntityDefinition::of('invoice')->lineFields()))->toBe([]);
        }

        $this->assertNoRawTimestamps($invoice, 'invoice');
    }
});

it('finds the same invoices for a restricted user through the third party column', function () {
    $all = $this->callTool(SearchInvoices::class, ['socid' => $this->customerId, 'limit' => 100, 'fields' => 'id'])->assertOk()->json();

    $this->actAsRestrictedUser();
    $restricted = $this->callTool(SearchInvoices::class, ['socid' => $this->customerId, 'limit' => 100, 'fields' => 'id'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => "(t.fk_soc:=:{$this->customerId})"])
        ->and($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids')
        ->and($restricted['items'])->toBe($all['items']);
});

it('keeps a restricted user to the customers they represent', function () {
    $outside = $this->customerId;
    $socids = $this->connectAsRestrictedUser();

    if (in_array($outside, $socids, true)) {
        $this->markTestSkipped('The customer of the latest invoice is represented by the restricted user.');
    }

    if (! app(SearchInvoices::class)->authorizedFor(app(McpContext::class))) {
        $this->markTestSkipped('The restricted user may not read invoices.');
    }

    $own = $this->callTool(SearchInvoices::class, ['socid' => $socids[0], 'limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();
    $expected = $this->raw->list('invoices', ['thirdparty_ids' => (string) $socids[0], 'limit' => 100, 'properties' => 'id']);

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => "(t.fk_soc:=:{$socids[0]})"])
        ->and($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids')
        ->and(array_column($own['items'], 'id'))->toBe(array_column($expected, 'id'))
        ->and(array_values(array_unique(array_column($own['items'], 'socid'))))->toBeIn([[], [(string) $socids[0]]]);

    $this->callTool(SearchInvoices::class, ['socid' => $outside])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});

it('filters on every status', function (string $status, string $code) {
    $page = $this->callTool(SearchInvoices::class, ['socid' => $this->customerId, 'status' => $status, 'limit' => 100, 'fields' => 'id,socid,status'])->assertOk()->json();

    expect(array_values(array_unique(array_column($page['items'], 'status'))))->toBeIn([[], [$code]])
        ->and(array_values(array_unique(array_column($page['items'], 'socid'))))->toBeIn([[], [(string) $this->customerId]]);
})->with([['draft', '0'], ['unpaid', '1'], ['paid', '2'], ['cancelled', '3']]);

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(SearchInvoices::class, ['socid' => $this->customerId, 'sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, ['ref', 'ref_ext', 'ref_client'], true) => 'text',
        isset(EntityDefinition::of('invoice')->dates()[$field]) => 'date',
        default => 'number',
    };

    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "invoices by {$field}");
})->with(fn(): array => EntityDefinition::of('invoice')->sortFields())->with(['ASC', 'DESC']);

it('returns an empty page for a customer without invoices and for an unknown customer', function () {
    $this->callTool(SearchInvoices::class, ['socid' => $this->liveCustomer()])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
    $this->callTool(SearchInvoices::class, ['socid' => 999999999])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});

it('refuses the fields Dolibarr does not return, naming them', function () {
    $this->callTool(SearchInvoices::class, ['socid' => $this->customerId, 'fields' => 'id,ref,totalttc'])->assertHasErrors(['Unknown field(s): totalttc.']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SearchInvoices::class, $arguments, $message);
})->with([
    'no customer' => [[], 'socid'],
    'customer zero' => [['socid' => 0], 'socid'],
    'negative customer' => [['socid' => -3], 'socid'],
    'customer list' => [['socid' => '1,2'], 'socid'],
    'injected customer' => [['socid' => '1) or (t.rowid:>:0'], 'socid'],
    'numeric status' => [['socid' => 1, 'status' => 2], 'status'],
    'unknown status' => [['socid' => 1, 'status' => 'validated'], 'The status argument must be one of: draft, unpaid, paid, cancelled.'],
    'limit 0' => [['socid' => 1, 'limit' => 0], 'limit'],
    'huge limit' => [['socid' => 1, 'limit' => 1000], 'limit'],
    'page 0' => [['socid' => 1, 'page' => 0], 'page'],
    'SQL sort column' => [['socid' => 1, 'sortfield' => 't.rowid'], 'sortfield'],
    'lowercase order' => [['socid' => 1, 'sortorder' => 'desc'], 'sortorder'],
    'raw filter' => [['socid' => 1, 'sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
