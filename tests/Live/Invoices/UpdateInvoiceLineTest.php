<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Invoices\UpdateInvoiceLine;
use Carbon\CarbonImmutable;
use Tests\Live\Invoices\Support\ManagesLiveInvoices;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, ManagesLiveInvoices::class);

/** Line fields Dolibarr derives from quantity, price and VAT rate. */
const LIVE_UPDATE_INVOICE_LINE_COMPUTED = [
    'total_ht', 'total_tva', 'total_ttc', 'total_localtax1', 'total_localtax2',
    'multicurrency_total_ht', 'multicurrency_total_tva', 'multicurrency_total_ttc',
    'multicurrency_total_localtax1', 'multicurrency_total_localtax2', 'marge_tx', 'marque_tx',
];

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $start = CarbonImmutable::parse('2026-01-01', app(DolibarrDates::class)->timezone);
    $this->invoiceId = $this->liveDraftInvoice($this->liveCustomer(), [
        ['desc' => 'MCP live test dated service', 'qty' => 2, 'subprice' => 1000, 'tva_tx' => 11, 'product_type' => 1, 'remise_percent' => 10,
            'date_start' => $start->getTimestamp(), 'date_end' => $start->addYear()->subDay()->getTimestamp()],
        ['desc' => 'MCP live test goods', 'qty' => 1, 'subprice' => 500, 'tva_tx' => 22, 'product_type' => 0],
    ]);
    $this->lines = fn(): array => $this->raw->get("invoices/{$this->invoiceId}")['lines'];
    $this->lineId = (int) ($this->lines)()[0]['id'];
});

afterEach(function () {
    $this->deleteLiveRecords();
});

it('changes the quantity and keeps every other field of the line', function () {
    $before = ($this->lines)();

    $result = $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId, 'qty' => 5])->assertOk()->json();
    $after = ($this->lines)();
    $ignored = array_flip([...LIVE_UPDATE_INVOICE_LINE_COMPUTED, 'qty']);

    expect($after[0]['qty'])->toBe('5')
        ->and(array_diff_key($after[0], $ignored))->toBe(array_diff_key($before[0], $ignored))
        ->and($after[1])->toBe($before[1])
        ->and((float) $after[0]['total_ht'])->toBe(4500.0)
        ->and(array_diff(array_keys($result['line']), EntityDefinition::of('invoice')->lineFields()))->toBe([])
        ->and($result['line'])->toMatchArray(['id' => (string) $this->lineId, 'qty' => '5', 'date_start' => app(DolibarrDates::class)->dateTime($before[0]['date_start'])])
        ->and($result['line']['date_start'])->toStartWith('2026-01-01T00:00:00')
        ->and($result['invoice'])->toMatchArray(['id' => (string) $this->invoiceId, 'total_ht' => $this->raw->get("invoices/{$this->invoiceId}")['total_ht']]);
});

it('changes the unit price, and Dolibarr derives the price in the invoice currency', function () {
    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId, 'subprice' => 1500])->assertOk();
    $line = ($this->lines)()[0];
    $invoice = $this->raw->get("invoices/{$this->invoiceId}");

    expect((float) $line['subprice'])->toBe(1500.0)
        ->and((float) $line['multicurrency_subprice'])->toBe(1500.0 * (float) $invoice['multicurrency_tx'])
        ->and((float) $line['total_ht'])->toBe(2700.0)
        ->and($line['desc'])->toBe('MCP live test dated service');
});

it('changes the description and the VAT rate together', function () {
    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId, 'desc' => 'MCP live test renamed', 'tva_tx' => 22])->assertOk();
    $line = ($this->lines)()[0];

    expect($line['desc'])->toBe('MCP live test renamed')
        ->and((float) $line['tva_tx'])->toBe(22.0)
        ->and((float) $line['total_tva'])->toBe(396.0)
        ->and($line['remise_percent'])->toBe('10');
});

it('changes the discount and the type of a free line', function () {
    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId, 'remise_percent' => 50, 'product_type' => 0])->assertOk();
    $line = ($this->lines)()[0];

    expect((float) $line['remise_percent'])->toBe(50.0)
        ->and($line['product_type'])->toBe('0')
        ->and((float) $line['total_ht'])->toBe(1000.0)
        ->and($line['desc'])->toBe('MCP live test dated service');
});

it('refuses a new type on a line of a catalogue product, leaving it untouched', function () {
    $product = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id,type'])[0] ?? null;

    if ($product === null) {
        $this->markTestSkipped('The instance has no product.');
    }

    $lineId = (int) $this->raw->post("invoices/{$this->invoiceId}/lines", ['desc' => 'MCP live test product', 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'fk_product' => (int) $product['id']]);

    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $lineId, 'product_type' => $product['type'] === '1' ? 0 : 1])
        ->assertHasErrors(["The line {$lineId} is a catalogue product, whose type cannot be changed."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and(collect(($this->lines)())->firstWhere('id', (string) $lineId)['product_type'])->toBe($product['type']);
});

it('refuses a line of another invoice, leaving both untouched', function () {
    $other = $this->liveDraftInvoice($this->liveCustomer());
    $before = $this->raw->get("invoices/{$other}")['lines'];

    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $other, 'line_id' => $this->lineId, 'qty' => 9])->assertHasErrors(["has no line {$this->lineId}."]);

    expect($this->raw->get("invoices/{$other}")['lines'])->toBe($before)
        ->and(($this->lines)()[0]['qty'])->toBe('2');
});

it('refuses a validated invoice', function () {
    $this->liveValidate($this->invoiceId);

    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId, 'qty' => 9])
        ->assertHasErrors(['is not a draft (status 1): only a draft can be changed.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports an invoice that does not exist', function () {
    $this->callTool(UpdateInvoiceLine::class, ['invoice_id' => 999999999, 'line_id' => $this->lineId, 'qty' => 9])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateInvoiceLine::class, ['invoice_id' => $this->invoiceId, 'line_id' => $this->lineId, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change: give at least one of desc, qty, subprice, tva_tx, remise_percent, product_type.'],
    'line zero' => [['line_id' => 0, 'qty' => 1], 'line id'],
    'empty description' => [['desc' => ''], 'desc'],
    'price as text' => [['subprice' => 'free'], 'subprice'],
    'VAT rate above 100' => [['tva_tx' => 200], 'tva tx'],
    'discount above 100' => [['remise_percent' => 101], 'remise percent'],
    'type outside the list' => [['product_type' => 2], 'The product_type argument must be one of: 0, 1.'],
    'dates' => [['date_start' => '2026-01-01'], 'Unknown argument(s): date_start.'],
    'product' => [['product_id' => 1], 'Unknown argument(s): product_id.'],
]);
