<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\DeleteProduct;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['produit.lire', 'produit.supprimer']);
});

it('reads the product, deletes it and names it', function () {
    $this->dolibarr->respond('GET', 'products/174', ['id' => '174', 'ref' => 'CABLE-1', 'label' => 'Cable']);
    $this->dolibarr->respond('DELETE', 'products/174', ['success' => ['code' => 200, 'message' => 'Object deleted']]);

    DolibarrServer::tool(DeleteProduct::class, ['product_id' => 174])
        ->assertOk()
        ->assertSee('{"deleted":{"id":174,"ref":"CABLE-1","label":"Cable"}}');

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET products/174', 'DELETE products/174']);
});

it('deletes nothing when the product does not exist', function () {
    $this->dolibarr->respond('GET', 'products/999', new DolibarrApiException('Not Found: Product not found', 404));

    DolibarrServer::tool(DeleteProduct::class, ['product_id' => 999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Product not found']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('reports a product Dolibarr keeps because it is used', function () {
    $this->dolibarr->respond('GET', 'products/174', ['id' => '174', 'ref' => 'CABLE-1', 'label' => 'Cable']);
    $this->dolibarr->respond('DELETE', 'products/174', new DolibarrApiException("Conflict: Can't delete, that product is probably used", 409));

    DolibarrServer::tool(DeleteProduct::class, ['product_id' => 174])
        ->assertHasErrors(["Dolibarr refused the request (HTTP 409): Conflict: Can't delete, that product is probably used"]);
});

it('refuses an invalid id before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(DeleteProduct::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'product id'],
    'negative' => [['product_id' => -3], 'product id'],
    'reference' => [['product_id' => 'CABLE-1'], 'product id'],
]);
