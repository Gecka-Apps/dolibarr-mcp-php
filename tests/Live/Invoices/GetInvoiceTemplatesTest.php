<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\GetInvoiceTemplates;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

/** Template status of each value of the status filter, from frequency and suspended. */
const LIVE_INVOICE_TEMPLATE_STATUSES = ['draft', 'active', 'suspended'];

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! in_array('get_invoice_templates', DolibarrServer::tools()->names(), true)) {
        expect(version_compare($this->status['dolibarr_version'], '23', '<'))->toBeTrue('get_invoice_templates is hidden on Dolibarr 23 or later.');
        $this->markTestSkipped('get_invoice_templates is not offered below Dolibarr 23.');
    }
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('returns a page of templates in the summary shape, with formatted dates', function () {
    $page = $this->callTool(GetInvoiceTemplates::class)->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0);

    foreach ($page['items'] as $template) {
        expect(array_diff(array_keys($template), EntityDefinition::of('invoice_template')->summary()))->toBe([]);
        $this->assertNoRawTimestamps($template, 'template');
    }
});

// Dolibarr calls draft a template without frequency; one with a frequency
// of 0, which generates nothing, counts as active or suspended.
it('filters on every status', function (string $status) {
    $page = $this->callTool(GetInvoiceTemplates::class, ['status' => $status, 'limit' => 100, 'fields' => 'id,frequency,suspended'])->assertOk()->json();

    foreach ($page['items'] as $template) {
        $state = match (true) {
            in_array($template['frequency'], [null, ''], true) => 'draft',
            $template['suspended'] === '1' => 'suspended',
            default => 'active',
        };

        expect($state)->toBe($status);
    }
})->with(LIVE_INVOICE_TEMPLATE_STATUSES);

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetInvoiceTemplates::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])->assertOk()->json();

    $kind = match (true) {
        in_array($field, ['title', 'unit_frequency'], true) => 'text',
        isset(EntityDefinition::of('invoice_template')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "templates by {$field}");
})->with(fn(): array => EntityDefinition::of('invoice_template')->sortFields())->with(['ASC', 'DESC']);

it('filters on a customer, and a restricted user only within the customers they represent', function () {
    $customerId = (int) $this->raw->list('invoices/templates', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'socid'])[0]['socid'];

    $page = $this->callTool(GetInvoiceTemplates::class, ['socid' => $customerId, 'limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)
        ->and(array_unique(array_column($page['items'], 'socid')))->toBe([(string) $customerId]);

    $socids = $this->connectAsRestrictedUser();

    if (! app(GetInvoiceTemplates::class)->authorizedFor(app(McpContext::class))) {
        $this->markTestSkipped('The restricted user may not read invoices.');
    }

    $own = $this->callTool(GetInvoiceTemplates::class, ['socid' => $socids[0], 'limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => "(t.fk_soc:=:{$socids[0]})"])
        ->and($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids')
        ->and(array_values(array_unique(array_column($own['items'], 'socid'))))->toBeIn([[], [(string) $socids[0]]]);

    if (! in_array($customerId, $socids, true)) {
        $this->callTool(GetInvoiceTemplates::class, ['socid' => $customerId])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
    }

    $all = $this->callTool(GetInvoiceTemplates::class, ['limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();
    expect(array_diff(array_map(intval(...), array_column($all['items'], 'socid')), $socids))->toBe([]);
});

it('returns an empty page for a customer without templates and past the last page', function () {
    $this->callTool(GetInvoiceTemplates::class, ['socid' => $this->liveCustomer()])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
    $this->callTool(GetInvoiceTemplates::class, ['page' => 99999])->assertOk()->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('refuses the fields Dolibarr does not return, naming them', function () {
    $this->callTool(GetInvoiceTemplates::class, ['fields' => 'id,titel'])->assertHasErrors(['Unknown field(s): titel.']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetInvoiceTemplates::class, $arguments, $message);
})->with([
    'invoice status' => [['status' => 'unpaid'], 'The status argument must be one of: draft, active, suspended.'],
    'numeric status' => [['status' => 0], 'status'],
    'customer zero' => [['socid' => 0], 'socid'],
    'customer list' => [['socid' => '1,2'], 'socid'],
    'SQL column' => [['sortfield' => 't.date_when'], 'sortfield'],
    'limit 0' => [['limit' => 0], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'customer_id instead of socid' => [['customer_id' => 1], 'Unknown argument(s): customer_id.'],
]);
