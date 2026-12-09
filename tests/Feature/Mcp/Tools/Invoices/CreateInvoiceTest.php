<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Invoices\CreateInvoice;
use Carbon\CarbonImmutable;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->user = $this->mcpUser(['can_write' => true]);
    $this->actAsMcpUser($this->user, ['facture.creer', 'societe.client.voir']);
    $this->dolibarr->respond('POST', 'invoices', 37062);
});

afterEach(fn() => CarbonImmutable::setTestNow());

it('publishes the arguments it takes, the customer required', function () {
    $schema = DolibarrServer::tools()->definition('create_invoice')['inputSchema'];

    expect($schema['required'])->toBe(['socid'])
        ->and(array_keys($schema['properties']))->toBe(['socid', 'date', 'due_date', 'lines'])
        ->and($schema['properties']['lines']['items']['additionalProperties'])->toBeFalse()
        ->and($schema['properties']['lines']['items']['required'])->toBe(['qty', 'subprice', 'tva_tx'])
        ->and(array_keys($schema['properties']['lines']['items']['properties']))->toBe(['desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_id', 'product_type']);
});

it('creates a draft without lines and returns its id', function () {
    DolibarrServer::tool(CreateInvoice::class, ['socid' => 1089])->assertOk()->assertSee('{"id":37062}');

    expect($this->dolibarr->calls)->toBe([['method' => 'POST', 'path' => 'invoices', 'data' => ['socid' => 1089]]]);
});

it('sends the dates as midnight in the zone of the Dolibarr server', function () {
    DolibarrServer::tool(CreateInvoice::class, ['socid' => 1089, 'date' => '2026-12-01', 'due_date' => '2026-12-31'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toBe([
        'socid' => 1089,
        'date' => CarbonImmutable::parse('2026-12-01 00:00', 'Pacific/Noumea')->getTimestamp(),
        'date_lim_reglement' => CarbonImmutable::parse('2026-12-31 00:00', 'Pacific/Noumea')->getTimestamp(),
    ])
        ->and($this->dolibarr->calls[0]['data']['date'])->toBe(1796043600);
});

it('sends the lines in order, a product line without its type, a discount when given', function () {
    DolibarrServer::tool(CreateInvoice::class, [
        'socid' => 1089,
        'lines' => [
            ['desc' => 'Hosting', 'qty' => 12, 'subprice' => 1500, 'tva_tx' => 11, 'product_type' => 1, 'remise_percent' => 10],
            ['desc' => 'Router', 'qty' => 1, 'subprice' => 9000.5, 'tva_tx' => 22, 'product_id' => 157],
            ['qty' => 2, 'subprice' => 300, 'tva_tx' => 0, 'product_id' => 158],
        ],
    ])->assertOk();

    expect($this->dolibarr->calls[0]['data']['lines'])->toBe([
        ['desc' => 'Hosting', 'qty' => 12, 'subprice' => 1500, 'tva_tx' => 11, 'remise_percent' => 10, 'product_type' => 1, 'rang' => 4],
        ['desc' => 'Router', 'qty' => 1, 'subprice' => 9000.5, 'tva_tx' => 22, 'fk_product' => 157, 'rang' => 5],
        ['desc' => '', 'qty' => 2, 'subprice' => 300, 'tva_tx' => 0, 'fk_product' => 158, 'rang' => 6],
    ]);
});

it('refuses a line breaking the line rule, naming it', function (array $line, string $message) {
    DolibarrServer::tool(CreateInvoice::class, [
        'socid' => 1089,
        'lines' => [
            ['desc' => 'Router', 'qty' => 1, 'subprice' => 9000, 'tva_tx' => 22, 'product_id' => 157],
            ['qty' => 12, 'subprice' => 1500, 'tva_tx' => 11, ...$line],
        ],
    ])->assertHasErrors(["lines.1: {$message}"]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'free line without type' => [['desc' => 'Hosting'], 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
    'free line without description' => [['product_type' => 1], 'A free line needs a description: give desc, or product_id for a product of the catalogue.'],
    'product with a type' => [['product_id' => 157, 'product_type' => 1], 'product_type is taken from the product: do not give it with product_id.'],
]);

it('refuses a due date before the invoice date, or before today without one', function (array $dates) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 10:00', 'Pacific/Noumea'));

    DolibarrServer::tool(CreateInvoice::class, ['socid' => 1089, ...$dates])
        ->assertHasErrors(['The due date cannot be before the invoice date.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'before the date' => [['date' => '2026-12-10', 'due_date' => '2026-12-09']],
    'before today' => [['due_date' => '2026-12-01']],
]);

it('accepts a due date on the invoice date', function () {
    DolibarrServer::tool(CreateInvoice::class, ['socid' => 1089, 'date' => '2026-12-10', 'due_date' => '2026-12-10'])->assertOk();
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateInvoice::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(function () {
    $line = ['desc' => 'Hosting', 'qty' => 1, 'subprice' => 100, 'tva_tx' => 11, 'product_type' => 1];

    return [
        'no customer' => [['lines' => [$line]], 'socid'],
        'customer name' => [['socid' => 'Acme'], 'socid'],
        'date in another format' => [['socid' => 1, 'date' => '01/12/2026'], 'date'],
        'date with a time' => [['socid' => 1, 'due_date' => '2026-12-01T10:00:00'], 'due date'],
        'impossible date' => [['socid' => 1, 'date' => '2026-02-30'], 'date'],
        'customer_id instead of socid' => [['customer_id' => 1], 'Unknown argument(s): customer_id.'],
        'lines not a list' => [['socid' => 1, 'lines' => $line], 'lines'],
        'line without VAT rate' => [['socid' => 1, 'lines' => [array_diff_key($line, ['tva_tx' => 0])]], 'lines.0 field must contain entries for'],
        'line without price' => [['socid' => 1, 'lines' => [array_diff_key($line, ['subprice' => 0])]], 'lines.0 field must contain entries for'],
        'line with an empty description' => [['socid' => 1, 'lines' => [[...$line, 'desc' => '']]], 'lines.0.desc'],
        'line with a total' => [['socid' => 1, 'lines' => [[...$line, 'total_ttc' => 111]]], 'lines.0'],
        'VAT rate above 100' => [['socid' => 1, 'lines' => [[...$line, 'tva_tx' => 111]]], 'lines.0.tva_tx'],
        'discount above 100' => [['socid' => 1, 'lines' => [[...$line, 'remise_percent' => 101]]], 'lines.0.remise_percent'],
        'negative discount' => [['socid' => 1, 'lines' => [[...$line, 'remise_percent' => -1]]], 'lines.0.remise_percent'],
        'unknown product type' => [['socid' => 1, 'lines' => [[...$line, 'product_type' => 2]]], 'lines.0.product_type'],
        'quantity as text' => [['socid' => 1, 'lines' => [[...$line, 'qty' => 'two']]], 'lines.0.qty'],
        'too many lines' => [['socid' => 1, 'lines' => array_fill(0, 101, $line)], 'lines'],
    ];
});

it('checks first that a restricted user may see the customer, before Dolibarr 23.0.3 only', function (string $version, bool $checked) {
    $this->actAsMcpUser($this->user, ['facture.creer'], new DolibarrVersion($version));

    DolibarrServer::tool(CreateInvoice::class, ['socid' => 1089])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe($checked ? ['thirdparties/1089', 'invoices'] : ['invoices']);
})->with([
    '22' => ['22.0.5', true],
    '23.0.2' => ['23.0.2', true],
    '23.0.3' => ['23.0.3', false],
    '24' => ['24.0.4', false],
]);

it('does not create the invoice of a customer the restricted user may not see', function () {
    $this->actAsMcpUser($this->user, ['facture.creer'], new DolibarrVersion('23.0.2'));
    $this->dolibarr->respond('GET', 'thirdparties/1089', new DolibarrApiException('Forbidden: Access not allowed for login', 403));

    DolibarrServer::tool(CreateInvoice::class, ['socid' => 1089])->assertHasErrors(['Third party 1089 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'invoices', new DolibarrApiException('Not Found: Thirdparty with id=9 not found or not allowed', 404));

    DolibarrServer::tool(CreateInvoice::class, ['socid' => 9])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Thirdparty with id=9 not found or not allowed']);
});
