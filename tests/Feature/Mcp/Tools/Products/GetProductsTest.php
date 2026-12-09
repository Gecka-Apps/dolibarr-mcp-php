<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\GetProducts;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire']);
});

it('requests the first page sorted by id with the summary properties', function () {
    $this->dolibarr->respond('GET', 'products', $this->dolibarrFixture('product/list'));

    $page = DolibarrServer::tool(GetProducts::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'products',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,ref,label,price,price_ttc,tva_tx,status,status_buy,type,stock_reel,barcode',
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['page'])->toBe(1)
        ->and($page['items'][0])->toBe($this->dolibarrFixture('product/list')[0]);
});

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetProducts::class, ['limit' => 5, 'page' => 3, 'sortfield' => $field, 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 5,
        'page' => 2,
        'sortfield' => $column,
        'sortorder' => 'DESC',
    ]);
})->with([
    'on sale' => ['status', 't.tosell'],
    'on purchase' => ['status_buy', 't.tobuy'],
    'type' => ['type', 't.fk_product_type'],
    'stock' => ['stock_reel', 't.stock'],
    'creation date' => ['date_creation', 't.datec'],
]);

it('refuses a sort field that is not an output field, listing the accepted ones', function (string $sortfield) {
    DolibarrServer::tool(GetProducts::class, ['sortfield' => $sortfield])
        ->assertHasErrors(['The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('product')->sortFields()) . '.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['t.ref', 'tosell', 'description']);

it('formats the dates of the requested fields', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '3', 'date_creation' => 1786965194, 'date_modification' => '']]);

    DolibarrServer::tool(GetProducts::class, ['fields' => 'id,date_creation,date_modification'])
        ->assertSee('{"count":1,"page":1,"items":[{"id":"3","date_creation":"2026-08-17T22:13:14+11:00","date_modification":null}]}');

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,date_creation,date_modification');
});

it('refuses the requested fields no product carries', function () {
    $this->dolibarr->respond('GET', 'products', [['id' => '3', 'ref' => 'A']]);

    DolibarrServer::tool(GetProducts::class, ['fields' => 'id,bogus'])->assertHasErrors(['Unknown field(s): bogus.']);
});

it('refuses paging arguments out of bounds and unknown arguments', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProducts::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'limit above the maximum' => [['limit' => 101], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'unknown argument' => [['category' => 4], 'Unknown argument(s): category.'],
]);

it('returns an empty page when Dolibarr finds nothing', function () {
    $this->dolibarr->respond('GET', 'products', []);

    DolibarrServer::tool(GetProducts::class, ['page' => 9])->assertOk()->assertSee('{"count":0,"page":9,"items":[]}');
});

it('turns a Dolibarr failure into an error result', function () {
    $this->dolibarr->respond('GET', 'products', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(GetProducts::class)->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden']);
});
