<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\SearchProductsByRef;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire']);
});

it('publishes the prefix first, required, then the list arguments', function () {
    $schema = DolibarrServer::tools()->definition('search_products_by_ref')['inputSchema'];

    expect($schema['required'])->toBe(['ref_prefix'])
        ->and(array_keys($schema['properties']))->toBe(['ref_prefix', 'limit', 'page', 'fields', 'sortfield', 'sortorder']);
});

it('searches the references starting with the text, in the standard tier', function () {
    $this->dolibarr->respond('GET', 'products', $this->dolibarrFixture('product/search'));

    $page = DolibarrServer::tool(SearchProductsByRef::class, ['ref_prefix' => ' GECK '])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'products',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => implode(',', EntityDefinition::of('product')->standard()),
            'sqlfilters' => "(t.ref:like:'GECK%')",
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and(array_keys($page['items'][0]))->toEqualCanonicalizing(EntityDefinition::of('product')->standard())
        ->and($page['items'][0]['date_creation'])->toMatch('/^\d{4}-\d{2}-\d{2}T/');
});

it('matches the caller text literally and cannot be steered into the filter', function (string $text, string $filter) {
    DolibarrServer::tool(SearchProductsByRef::class, ['ref_prefix' => $text])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe($filter);
})->with([
    'wildcards' => ['10%_', "(t.ref:like:'10\\%\\_%')"],
    'backslash' => ['A\\B', "(t.ref:like:'A\\\\B%')"],
    'criterion injection' => ["x') or (t.rowid:>:0) or (t.ref:like:'x", "(t.ref:like:'x__ or _t.rowid:>:0_ or _t.ref:like:_x%')"],
    'double quote' => ['a"b', "(t.ref:like:'a_b%')"],
    'control character' => ["a\tb", "(t.ref:like:'a_b%')"],
]);

it('narrows the request to the requested fields', function () {
    DolibarrServer::tool(SearchProductsByRef::class, ['ref_prefix' => 'A', 'fields' => 'id,ref', 'limit' => 5, 'page' => 2, 'sortfield' => 'ref'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 5,
        'page' => 1,
        'sortfield' => 't.ref',
        'properties' => 'id,ref',
    ]);
});

it('refuses a missing, blank or too long prefix before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SearchProductsByRef::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'ref prefix'],
    'blank' => [['ref_prefix' => '   '], 'ref prefix'],
    'too long' => [['ref_prefix' => str_repeat('x', 129)], 'ref prefix'],
    'not a string' => [['ref_prefix' => ['A']], 'ref prefix'],
    'unknown argument' => [['ref_prefix' => 'A', 'label' => 'B'], 'Unknown argument(s): label.'],
]);

it('returns an empty page when nothing matches', function () {
    $this->dolibarr->respond('GET', 'products', []);

    DolibarrServer::tool(SearchProductsByRef::class, ['ref_prefix' => 'zzz'])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});
