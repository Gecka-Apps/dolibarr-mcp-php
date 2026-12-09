<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\SupplierOrders\CreateSupplierOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Midnight of 2026-12-16 in the zone of the fixtures, Pacific/Noumea. */
const CREATE_SUPPLIER_ORDER_DEC_16 = 1797339600;

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['fournisseur.commande.creer', 'societe.client.voir']);
    $this->dolibarr->respond('POST', 'supplierorders', 7);
    $this->dolibarr->respond('GET', 'products/157', ['id' => '157', 'type' => '1']);
});

it('publishes the arguments it takes, with a closed line schema', function () {
    $schema = DolibarrServer::tools()->definition('create_supplier_order')['inputSchema'];
    $line = $schema['properties']['lines']['items'];

    expect($schema['required'])->toBe(['socid'])
        ->and(array_keys($schema['properties']))->toBe(['socid', 'ref_supplier', 'delivery_date', 'note_public', 'note_private', 'lines'])
        ->and($line['additionalProperties'])->toBeFalse()
        ->and($line['required'])->toEqualCanonicalizing(['qty', 'subprice', 'tva_tx']);
});

it('creates a supplier order without lines', function () {
    DolibarrServer::tool(CreateSupplierOrder::class, ['socid' => 23])->assertOk()->assertSee('{"id":7}');

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'POST',
        'path' => 'supplierorders',
        'data' => ['socid' => 23],
    ]]);
});

it('sends the header fields and the lines under the names Dolibarr reads, with the type of each product', function () {
    DolibarrServer::tool(CreateSupplierOrder::class, [
        'socid' => 23,
        'ref_supplier' => 'Q-2026-118',
        'delivery_date' => '2026-12-16',
        'note_public' => 'Deliver to the warehouse',
        'note_private' => 'Negotiated price',
        'lines' => [
            ['product_id' => 157, 'qty' => 3, 'subprice' => 1200, 'tva_tx' => 11, 'ref_supplier' => 'SKU-9'],
            ['desc' => 'Transport', 'qty' => 1, 'subprice' => 5000, 'tva_tx' => 22, 'product_type' => 1, 'remise_percent' => 5],
            ['desc' => 'Licence, second seat', 'product_id' => 157, 'qty' => 1, 'subprice' => 1200, 'tva_tx' => 11],
        ],
    ])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['products/157', 'supplierorders'])
        ->and($this->dolibarr->calls[1]['data'])->toBe([
            'socid' => 23,
            'ref_supplier' => 'Q-2026-118',
            'note_public' => 'Deliver to the warehouse',
            'note_private' => 'Negotiated price',
            'delivery_date' => CREATE_SUPPLIER_ORDER_DEC_16,
            'lines' => [
                ['desc' => '', 'qty' => 3, 'subprice' => 1200, 'tva_tx' => 11, 'product_type' => 1, 'fk_product' => 157, 'ref_supplier' => 'SKU-9', 'ref_fourn' => 'SKU-9', 'rang' => 4],
                ['desc' => 'Transport', 'qty' => 1, 'subprice' => 5000, 'tva_tx' => 22, 'product_type' => 1, 'remise_percent' => 5, 'rang' => 5],
                ['desc' => 'Licence, second seat', 'qty' => 1, 'subprice' => 1200, 'tva_tx' => 11, 'product_type' => 1, 'fk_product' => 157, 'rang' => 6],
            ],
        ]);
});

it('creates nothing when a product of a line cannot be read', function () {
    $this->dolibarr->respond('GET', 'products/157', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(CreateSupplierOrder::class, ['socid' => 23, 'lines' => [
        ['product_id' => 157, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0],
    ]])->assertHasErrors(['Product 157 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['products/157']);
});

it('checks first that a restricted user may see the supplier', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['fournisseur.commande.creer']);
    $this->dolibarr->respond('GET', 'thirdparties/23', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(CreateSupplierOrder::class, ['socid' => 23, 'lines' => [
        ['product_id' => 157, 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0],
    ]])->assertHasErrors(['Third party 23 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['thirdparties/23']);
});

it('refuses a line breaking the line rule, naming it, before calling Dolibarr', function (array $line, string $message) {
    DolibarrServer::tool(CreateSupplierOrder::class, ['socid' => 23, 'lines' => [
        ['desc' => 'ok', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 1],
        ['qty' => 1, 'subprice' => 1, 'tva_tx' => 0, ...$line],
    ]])->assertHasErrors(["lines.1: {$message}"]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'free line without description' => [['product_type' => 1], 'A free line needs a description: give desc, or product_id for a product of the catalogue.'],
    'free line without type' => [['desc' => 'Transport'], 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
    'product with a type' => [['product_id' => 157, 'product_type' => 0], 'product_type is taken from the product: do not give it with product_id.'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateSupplierOrder::class, ['socid' => 23, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'unknown line field' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0, 'total_ht' => 1]]], 'lines.0'],
    'line without VAT' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'product_type' => 0]]], 'lines.0'],
    'line type outside the list' => [['lines' => [['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 3]]], 'lines.0.product_type'],
    'lines as an object' => [['lines' => ['desc' => 'x']], 'lines'],
    'too many lines' => [['lines' => array_fill(0, 101, ['desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0])], 'lines'],
    'order date' => [['date' => '2026-12-02'], 'Unknown argument(s): date.'],
    'reference too long' => [['ref_supplier' => str_repeat('x', 256)], 'ref supplier'],
    'supplier_id instead of socid' => [['supplier_id' => 23], 'Unknown argument(s): supplier_id.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'supplierorders', new DolibarrApiException('Internal Server Error: Error creating order', 500));

    DolibarrServer::tool(CreateSupplierOrder::class, ['socid' => 23])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500): Internal Server Error: Error creating order']);
});
