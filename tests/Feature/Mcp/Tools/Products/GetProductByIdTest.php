<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\GetProductById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire']);
    $this->product = $this->dolibarrFixture('product/detail');
    $this->dolibarr->respond('GET', "products/{$this->product['id']}", $this->product);
});

it('returns every field of the product, dates formatted, in one call', function () {
    $product = DolibarrServer::tool(GetProductById::class, ['product_id' => (int) $this->product['id']])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => "products/{$this->product['id']}", 'data' => []]])
        ->and(array_keys($product))->toBe(array_keys($this->product))
        ->and($product['date_creation'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/')
        ->and($product['note_private'])->toBe($this->product['note_private']);
});

it('keeps only the requested fields', function () {
    DolibarrServer::tool(GetProductById::class, ['product_id' => (int) $this->product['id'], 'fields' => 'id,ref,type'])
        ->assertOk()
        ->assertSee(json_encode(['id' => $this->product['id'], 'ref' => $this->product['ref'], 'type' => $this->product['type']]));
});

it('refuses the fields the product does not have', function () {
    DolibarrServer::tool(GetProductById::class, ['product_id' => (int) $this->product['id'], 'fields' => 'id,bogus'])
        ->assertHasErrors(['Unknown field(s): bogus.']);
});

it('reports a product that does not exist', function () {
    $this->dolibarr->respond('GET', 'products/999', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(GetProductById::class, ['product_id' => 999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Product not found']);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProductById::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'product id'],
    'zero' => [['product_id' => 0], 'product id'],
    'reference' => [['product_id' => 'ABOSMS'], 'product id'],
    'unknown argument' => [['product_id' => 1, 'ref' => 'A'], 'Unknown argument(s): ref.'],
]);
