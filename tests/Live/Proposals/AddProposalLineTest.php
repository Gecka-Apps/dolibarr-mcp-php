<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Proposals\AddProposalLine;
use Tests\Live\Proposals\SeedsProposals;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsProposals::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

afterEach(function () {
    $this->deleteSeeds();
});

it('appends a line after the existing ones and updates the totals', function () {
    $id = $this->seedProposal();

    $result = $this->callTool(AddProposalLine::class, ['proposal_id' => $id, 'desc' => 'MCP live test added', 'qty' => 3, 'subprice' => 10, 'tva_tx' => 0, 'remise_percent' => 50, 'product_type' => 1])
        ->assertOk()
        ->json();
    $stored = $this->raw->get("proposals/{$id}");

    expect($result['line_id'])->toBeInt()
        ->and(array_column($stored['lines'], 'desc'))->toBe(['MCP live test line A', 'MCP live test line B', 'MCP live test added'])
        ->and((string) end($stored['lines'])['id'])->toBe((string) $result['line_id'])
        ->and((float) end($stored['lines'])['total_ht'])->toBe(15.0)
        ->and((float) $stored['total_ht'])->toBe(265.0);
});

it('places a line at the position given', function () {
    $id = $this->seedProposal();

    $this->callTool(AddProposalLine::class, ['proposal_id' => $id, 'desc' => 'MCP live test first', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0, 'rang' => 1])->assertOk();

    expect(array_column($this->raw->get("proposals/{$id}")['lines'], 'desc'))->toBe(['MCP live test first', 'MCP live test line A', 'MCP live test line B']);
});

it('stores the type of the product of the line, read from the product, with or without a description', function (bool $described) {
    $id = $this->seedProposal();
    $service = $this->raw->list('products', ['limit' => 1, 'mode' => 2, 'properties' => 'id'])[0];

    $result = $this->callTool(AddProposalLine::class, [
        'proposal_id' => $id, 'qty' => 1, 'subprice' => 10, 'tva_tx' => 0, 'product_id' => (int) $service['id'],
        ...($described ? ['desc' => 'MCP live test service'] : []),
    ])->assertOk()->json();
    $line = collect($this->raw->get("proposals/{$id}")['lines'])->firstWhere('id', (string) $result['line_id']);

    expect($line)->toMatchArray(['fk_product' => (string) $service['id'], 'product_type' => '1', 'desc' => $described ? 'MCP live test service' : '']);
})->with(['with a description' => true, 'without a description' => false]);

it('refuses a proposal that is not a draft, adding nothing', function (string $status) {
    $id = $this->seedProposal($status);

    $this->callTool(AddProposalLine::class, ['proposal_id' => $id, 'desc' => 'MCP live test refused', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0])
        ->assertHasErrors(['is not a draft (status ']);

    expect($this->raw->get("proposals/{$id}")['lines'])->toHaveCount(2);
})->with(['validated', 'signed', 'not_signed', 'billed']);

it('reports a product or a proposal that does not exist', function (string $which, string $message) {
    $id = $which === 'proposal' ? 999999999 : $this->seedProposal();

    $this->callTool(AddProposalLine::class, ['proposal_id' => $id, 'desc' => 'MCP live test', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, ...($which === 'product' ? ['product_id' => 999999999] : ['product_type' => 0])])
        ->assertHasErrors([$message]);

    if ($which === 'product') {
        expect($this->raw->get("proposals/{$id}")['lines'])->toHaveCount(2);
    }
})->with([
    'proposal' => ['proposal', 'Dolibarr refused the request (HTTP 404)'],
    'product' => ['product', 'Product 999999999 does not exist or is not visible to you.'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(AddProposalLine::class, [...['proposal_id' => 1, 'desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0], ...$arguments], $message);
})->with([
    'description as null' => [['desc' => null], 'desc'],
    'empty description' => [['desc' => ''], 'desc'],
    'product line with a type' => [['product_id' => 1], 'product_type is taken from the product: do not give it with product_id.'],
    'no quantity' => [['qty' => null], 'qty'],
    'quantity as text' => [['qty' => 'one'], 'qty'],
    'no price' => [['subprice' => null], 'subprice'],
    'no VAT rate' => [['tva_tx' => null], 'tva tx'],
    'VAT rate above 100' => [['tva_tx' => 101], 'tva tx'],
    'discount above 100' => [['remise_percent' => 101], 'remise percent'],
    'product type 9' => [['product_type' => 9], 'The product_type argument must be one of: 0, 1.'],
    'position 0' => [['rang' => 0], 'rang'],
    'product 0' => [['product_id' => 0], 'product id'],
    'total' => [['total_ht' => 1], 'Unknown argument(s): total_ht.'],
    'Dolibarr product name' => [['fk_product' => 1], 'Unknown argument(s): fk_product.'],
]);

it('refuses a free line without its description or its type before calling Dolibarr', function (string $missing, string $message) {
    $arguments = ['proposal_id' => 1, 'desc' => 'x', 'qty' => 1, 'subprice' => 1, 'tva_tx' => 0, 'product_type' => 0];
    unset($arguments[$missing]);

    $this->assertRefusedLocally(AddProposalLine::class, $arguments, $message);
})->with([
    'no description' => ['desc', 'A free line needs a description: give desc, or product_id for a product of the catalogue.'],
    'no type' => ['product_type', 'A free line needs its type: give product_type (0 for a product, 1 for a service).'],
]);
