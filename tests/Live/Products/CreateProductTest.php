<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\CreateProduct;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];

    // Create a product through the tool, remember it for deletion and
    // return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateProduct::class, $arguments)->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->created[] = $result['id'];

        return $this->raw->get("products/{$result['id']}");
    };
    $this->ref = fn(): string => 'MCPLIVE-' . strtoupper(bin2hex(random_bytes(4)));
});

afterEach(function () {
    $this->deleteLiveRecords(array_map(fn(int $id): string => "products/{$id}", $this->created ?? []));
});

it('creates a service priced including tax, on sale and on purchase', function () {
    $ref = ($this->ref)();

    $stored = ($this->create)([
        'ref' => $ref,
        'label' => 'MCP live test products',
        'type' => 'service',
        'description' => 'Created by the live suite',
        'price_ttc' => 111,
        'tva_tx' => 11,
        'status' => 1,
        'status_buy' => 1,
    ]);

    expect($stored)->toMatchArray([
        'ref' => $ref,
        'label' => 'MCP live test products',
        'type' => '1',
        'description' => 'Created by the live suite',
        'price_base_type' => 'TTC',
        'status' => '1',
        'status_buy' => '1',
    ])
        ->and((float) $stored['price_ttc'])->toBe(111.0)
        ->and((float) $stored['price'])->toBe(100.0)
        ->and((float) $stored['tva_tx'])->toBe(11.0);
});

it('creates a physical product priced excluding tax, by default neither on sale nor on purchase', function () {
    $stored = ($this->create)(['ref' => ($this->ref)(), 'label' => 'MCP live test products', 'type' => 'product', 'price' => 12]);

    expect($stored)->toMatchArray(['type' => '0', 'price_base_type' => 'HT', 'status' => '0', 'status_buy' => '0'])
        ->and((float) $stored['price'])->toBe(12.0)
        ->and((float) $stored['tva_tx'])->toBe(0.0);
});

it('refuses a reference already in use, case aside, creating nothing', function () {
    $ref = ($this->ref)();
    ($this->create)(['ref' => $ref, 'label' => 'MCP live test products', 'type' => 'product']);

    $this->callTool(CreateProduct::class, ['ref' => mb_strtolower($ref), 'label' => 'MCP live test products', 'type' => 'product'])
        ->assertHasErrors(["A product with the reference '{$ref}' already exists"]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateProduct::class, [...['ref' => 'MCPLIVE-X', 'label' => 'MCP live test products', 'type' => 'product'], ...$arguments], $message);
})->with([
    'type as a number' => [['type' => 1], 'The type argument must be one of: product, service.'],
    'type as text number' => [['type' => '1'], 'The type argument must be one of: product, service.'],
    'reference with a space' => [['ref' => 'MCP LIVE'], 'ref'],
    'reference with a double quote' => [['ref' => 'MCP"LIVE'], 'ref'],
    'reference too long' => [['ref' => str_repeat('X', 129)], 'ref'],
    'empty reference' => [['ref' => ''], 'ref'],
    'label too long' => [['label' => str_repeat('x', 256)], 'label'],
    'blank label' => [['label' => ' '], 'label'],
    'negative price' => [['price' => -0.01], 'price'],
    'price as text' => [['price' => 'free'], 'price'],
    'both prices' => [['price' => 1, 'price_ttc' => 1], 'Give price or price_ttc, not both.'],
    'negative VAT rate' => [['tva_tx' => -1], 'tva tx'],
    'status 2' => [['status' => 2], 'The status argument must be one of: 0, 1.'],
    'initial stock' => [['stock' => 3], 'Unknown argument(s): stock.'],
]);

it('requires the reference, the label and the type', function (string $missing) {
    $this->assertRefusedLocally(CreateProduct::class, array_diff_key(['ref' => 'MCPLIVE-X', 'label' => 'MCP live test products', 'type' => 'product'], [$missing => true]), $missing);
})->with(['ref', 'label', 'type']);
