<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Mcp\McpContext;
use App\Mcp\Tools\Invoices\CreateInvoice;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->customerId = $this->liveCustomer();

    // Create an invoice through the tool, remember it for deletion and
    // return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateInvoice::class, ['socid' => $this->customerId, ...$arguments])->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->trackInvoice($result['id']);

        return $this->raw->get("invoices/{$result['id']}");
    };
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('creates a draft without lines, dated today and due the same day', function () {
    $stored = ($this->create)([]);
    $dates = app(DolibarrDates::class);

    expect($stored)->toMatchArray(['status' => '0', 'socid' => (string) $this->customerId, 'lines' => []])
        ->and($stored['ref'])->toStartWith('(PROV')
        ->and($dates->date($stored['date']))->toBe($dates->today()->format('Y-m-d'))
        ->and($dates->date($stored['date_lim_reglement']))->toBe($dates->today()->format('Y-m-d'));
});

it('stores the given dates as the same calendar days', function () {
    $stored = ($this->create)(['date' => '2026-11-03', 'due_date' => '2026-12-31']);
    $dates = app(DolibarrDates::class);

    expect($dates->date($stored['date']))->toBe('2026-11-03')
        ->and($dates->date($stored['date_lim_reglement']))->toBe('2026-12-31');

    $this->assertConfiguredZoneMatches($stored, ['date', 'date_lim_reglement']);
});

it('creates the lines in order, a product line typed by its product, a discount where given', function () {
    $product = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => 'id,type'])[0] ?? null;

    if ($product === null) {
        $this->markTestSkipped('The instance has no product.');
    }

    $stored = ($this->create)(['lines' => [
        ['desc' => 'MCP live test service', 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 11, 'product_type' => 1, 'remise_percent' => 10],
        ['desc' => 'MCP live test product', 'qty' => 1, 'subprice' => 500, 'tva_tx' => 22, 'product_id' => (int) $product['id']],
        ['desc' => 'MCP live test goods', 'qty' => 3, 'subprice' => 100, 'tva_tx' => 0, 'product_type' => 0],
    ]]);

    expect(array_column($stored['lines'], 'desc'))->toBe(['MCP live test service', 'MCP live test product', 'MCP live test goods'])
        ->and(array_column($stored['lines'], 'product_type'))->toBe(['1', $product['type'], '0'])
        ->and(array_map(floatval(...), array_column($stored['lines'], 'remise_percent')))->toBe([10.0, 0.0, 0.0])
        ->and($stored['lines'][1]['fk_product'])->toBe($product['id'])
        ->and((float) $stored['total_ht'])->toBe(2600.0)
        ->and((float) $stored['total_tva'])->toBe(308.0);

    $ranks = array_map(intval(...), array_column($stored['lines'], 'rang'));
    expect($ranks)->toBe(array_values(array_unique($ranks)))
        ->and($ranks)->toEqual(collect($ranks)->sort()->values()->all());
});

it('checks first that a restricted user may see the customer, before Dolibarr 23.0.3', function () {
    $this->actAsRestrictedUser();
    ($this->create)([]);

    $paths = array_column($this->dolibarr->calls, 'path');

    expect($paths)->toBe(version_compare($this->status['dolibarr_version'], '23.0.3', '>=') ? ['invoices'] : ["thirdparties/{$this->customerId}", 'invoices']);
});

it('lets a restricted user invoice only a customer they represent', function () {
    $outside = $this->customerId;
    $socids = $this->connectAsRestrictedUser();

    if (! app(CreateInvoice::class)->authorizedFor(app(McpContext::class))) {
        $this->markTestSkipped('The restricted user may not create invoices.');
    }

    $latest = fn(): array => $this->raw->list('invoices', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']);
    $before = $latest();

    $this->callTool(CreateInvoice::class, ['socid' => $outside])->assertHasErrors([
        version_compare($this->status['dolibarr_version'], '23.0.3', '>=') ? 'Dolibarr refused the request' : "Third party {$outside} does not exist or is not visible to you.",
    ]);

    expect($latest())->toBe($before);

    $created = $this->callTool(CreateInvoice::class, ['socid' => $socids[0]])->assertOk()->json();
    $this->trackInvoice($created['id']);

    expect($this->raw->get("invoices/{$created['id']}")['socid'])->toBe((string) $socids[0]);
});

it('reports a customer that does not exist, without creating anything', function () {
    $before = $this->raw->list('invoices', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']);

    $this->callTool(CreateInvoice::class, ['socid' => 999999999])->assertHasErrors(['Dolibarr refused the request']);

    expect($this->raw->list('invoices', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']))->toBe($before);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateInvoice::class, ['socid' => $this->customerId, ...$arguments], $message);
})->with(function () {
    $line = ['desc' => 'MCP live test', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1];

    return [
        'customer as text' => [['socid' => 'Acme'], 'socid'],
        'customer zero' => [['socid' => 0], 'socid'],
        'customer_id instead of socid' => [['customer_id' => 1], 'Unknown argument(s): customer_id.'],
        'date in French format' => [['date' => '02/12/2026'], 'date'],
        'impossible date' => [['date' => '2026-13-01'], 'date'],
        'timestamp date' => [['date' => 1796130000], 'date'],
        'due date before the date' => [['date' => '2026-12-10', 'due_date' => '2026-12-01'], 'The due date cannot be before the invoice date.'],
        'free line without type' => [['lines' => [array_diff_key($line, ['product_type' => 0])]], 'lines.0: A free line needs its type'],
        'free line without description' => [['lines' => [array_diff_key($line, ['desc' => 0])]], 'lines.0: A free line needs a description'],
        'product line with a type' => [['lines' => [[...$line, 'product_id' => 1]]], 'lines.0: product_type is taken from the product'],
        'line with a discount above 100' => [['lines' => [[...$line, 'remise_percent' => 150]]], 'lines.0.remise_percent'],
        'line without VAT rate' => [['lines' => [array_diff_key($line, ['tva_tx' => 0])]], 'lines.0'],
        'line with a total' => [['lines' => [[...$line, 'total_ht' => 100]]], 'lines.0'],
        'line with a negative VAT rate' => [['lines' => [[...$line, 'tva_tx' => -1]]], 'lines.0.tva_tx'],
        'line with a product name' => [['lines' => [[...$line, 'product_id' => 'ROUTER']]], 'lines.0.product_id'],
        'line as text' => [['lines' => ['one router']], 'lines.0'],
        'too many lines' => [['lines' => array_fill(0, 101, $line)], 'lines'],
        'Python due date column' => [['date_lim_reglement' => '2026-12-31'], 'Unknown argument(s): date_lim_reglement.'],
        'project' => [['project_id' => 1], 'Unknown argument(s): project_id.'],
    ];
});
