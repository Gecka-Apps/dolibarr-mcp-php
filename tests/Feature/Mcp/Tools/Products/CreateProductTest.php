<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\CreateProduct;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['produit.creer']);
    $this->dolibarr->respond('GET', 'products', []);
    $this->dolibarr->respond('POST', 'products', 42);
});

it('publishes the arguments it takes, reference, label and type required', function () {
    $schema = DolibarrServer::tools()->definition('create_product')['inputSchema'];

    expect($schema['required'])->toBe(['ref', 'label', 'type'])
        ->and(array_keys($schema['properties']))->toBe(['ref', 'label', 'type', 'description', 'price', 'price_ttc', 'tva_tx', 'status', 'status_buy'])
        ->and($schema['properties']['type']['enum'])->toBe(['product', 'service']);
});

it('checks the reference is free, then creates a service as type 1', function () {
    DolibarrServer::tool(CreateProduct::class, ['ref' => 'DEV_WEB', 'label' => ' Web development ', 'type' => 'service'])
        ->assertOk()
        ->assertSee('{"id":42}');

    expect($this->dolibarr->calls)->toBe([
        [
            'method' => 'GET',
            'path' => 'products',
            'data' => ['limit' => 25, 'properties' => 'id,ref', 'sqlfilters' => "(t.ref:like:'DEV\\_WEB')"],
        ],
        [
            'method' => 'POST',
            'path' => 'products',
            'data' => ['ref' => 'DEV_WEB', 'label' => 'Web development', 'type' => 1],
        ],
    ]);
});

it('sends the price with its base and the optional fields', function (array $price, array $expected) {
    DolibarrServer::tool(CreateProduct::class, [
        'ref' => 'CABLE-1',
        'label' => 'Cable',
        'type' => 'product',
        'description' => 'RJ45',
        'tva_tx' => 11,
        'status' => 1,
        'status_buy' => 0,
        ...$price,
    ])->assertOk();

    expect($this->dolibarr->calls[1]['data'])->toBe([
        'ref' => 'CABLE-1',
        'label' => 'Cable',
        'type' => 0,
        'description' => 'RJ45',
        'tva_tx' => 11,
        'status' => 1,
        'status_buy' => 0,
        ...$expected,
    ]);
})->with([
    'excluding tax' => [['price' => 12.5], ['price' => 12.5, 'price_base_type' => 'HT']],
    'including tax' => [['price_ttc' => 13], ['price_ttc' => 13.0, 'price_base_type' => 'TTC']],
]);

it('refuses a reference already in use, case aside, without creating anything', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '5', 'ref' => 'CABLEX1'], ['id' => '7', 'ref' => 'CABLE-1']]);

    DolibarrServer::tool(CreateProduct::class, ['ref' => 'cable-1', 'label' => 'Cable', 'type' => 'product'])
        ->assertHasErrors(["A product with the reference 'CABLE-1' already exists (id 7)."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses what Dolibarr would store wrongly or fail on', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateProduct::class, ['ref' => 'CABLE-1', 'label' => 'Cable', 'type' => 'product', ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'type as a number' => [['type' => 1], 'The type argument must be one of: product, service.'],
    'unknown type' => [['type' => 'good'], 'The type argument must be one of: product, service.'],
    'reference with a space' => [['ref' => 'CABLE 1'], 'ref'],
    'reference with a slash' => [['ref' => 'A/B'], 'ref'],
    'reference with a quote' => [['ref' => "A'B"], 'ref'],
    'reference too long' => [['ref' => str_repeat('x', 129)], 'ref'],
    'blank label' => [['label' => '  '], 'label'],
    'negative price' => [['price' => -1], 'price'],
    'both prices' => [['price' => 10, 'price_ttc' => 11], 'Give price or price_ttc, not both.'],
    'VAT rate above 100' => [['tva_tx' => 101], 'tva tx'],
    'status outside the list' => [['status' => 2], 'The status argument must be one of: 0, 1.'],
    'initial stock' => [['stock' => 5], 'Unknown argument(s): stock.'],
]);

it('requires the reference, the label and the type', function (string $missing) {
    $arguments = array_diff_key(['ref' => 'CABLE-1', 'label' => 'Cable', 'type' => 'product'], [$missing => true]);

    DolibarrServer::tool(CreateProduct::class, $arguments)->assertHasErrors([$missing]);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['ref', 'label', 'type']);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'products', new DolibarrApiException('Internal Server Error: Error creating product', 500));

    DolibarrServer::tool(CreateProduct::class, ['ref' => 'CABLE-1', 'label' => 'Cable', 'type' => 'product'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500): Internal Server Error: Error creating product']);
});
