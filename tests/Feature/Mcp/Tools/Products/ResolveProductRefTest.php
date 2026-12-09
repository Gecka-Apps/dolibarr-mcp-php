<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\ResolveProductRef;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire']);
});

it('looks the reference up through a literal filter, never through the URL path', function () {
    $product = $this->dolibarrFixture('product/search')[0];
    $this->dolibarr->respond('GET', 'products', [$product]);

    $result = DolibarrServer::tool(ResolveProductRef::class, ['ref' => $product['ref']])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'products',
        'data' => [
            'limit' => 25,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => implode(',', EntityDefinition::of('product')->standard()),
            'sqlfilters' => "(t.ref:like:'REF-0001')",
        ],
    ]])
        ->and($result['status'])->toBe('ok')
        ->and($result['product']['id'])->toBe($product['id'])
        ->and($result['product']['date_creation'])->toMatch('/^\d{4}-\d{2}-\d{2}T/');
});

it('ignores case', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '7', 'ref' => 'SKU-0042']]);

    expect(DolibarrServer::tool(ResolveProductRef::class, ['ref' => 'sku-0042'])->json())
        ->toBe(['status' => 'ok', 'product' => ['id' => '7', 'ref' => 'SKU-0042']]);
});

it('keeps only the exact reference among what the widened filter matches', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '1', 'ref' => 'A_B_'], ['id' => '2', 'ref' => 'A(B)']]);

    $result = DolibarrServer::tool(ResolveProductRef::class, ['ref' => 'A(B)'])->json();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe("(t.ref:like:'A_B_')")
        ->and($result)->toBe(['status' => 'ok', 'product' => ['id' => '2', 'ref' => 'A(B)']]);
});

it('escapes wildcards so they match themselves', function () {
    $this->dolibarr->respond('GET', 'products', []);

    DolibarrServer::tool(ResolveProductRef::class, ['ref' => 'BMS_immo%'])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe("(t.ref:like:'BMS\\_immo\\%')");
});

it('reports a reference no product has', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '1', 'ref' => 'AXB']]);

    expect(DolibarrServer::tool(ResolveProductRef::class, ['ref' => 'A(B'])->json())
        ->toBe(['status' => 'not_found', 'message' => "No product has the reference 'A(B'."]);
});

it('reports several products sharing the reference', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '1', 'ref' => 'X1'], ['id' => '9', 'ref' => 'x1']]);

    $result = DolibarrServer::tool(ResolveProductRef::class, ['ref' => 'X1'])->json();

    expect($result['status'])->toBe('ambiguous')
        ->and(array_column($result['products'], 'id'))->toBe(['1', '9']);
});

it('refuses a missing, blank or too long reference before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(ResolveProductRef::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'ref'],
    'blank' => [['ref' => ''], 'ref'],
    'too long' => [['ref' => str_repeat('x', 129)], 'ref'],
    'number' => [['ref' => 100530], 'ref'],
    'fields' => [['ref' => 'A', 'fields' => 'id'], 'Unknown argument(s): fields.'],
]);
