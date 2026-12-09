<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Categories\GetCategories;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['categorie.lire']);
});

it('lists every type by default, the type codes written as names', function () {
    $this->dolibarr->respond('GET', 'categories', $this->dolibarrFixture('category/list'));

    $page = DolibarrServer::tool(GetCategories::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'categories',
        'data' => ['limit' => 20, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => 'id,label,type,fk_parent'],
    ]])
        ->and($page['count'])->toBe(10)
        ->and(array_column($page['items'], 'type'))->toBe(['contact', 'customer', 'customer', 'product', 'product', 'product', 'product', 'product', 'product', 'product']);
});

it('filters on the type by name, never by code', function (string $type) {
    DolibarrServer::tool(GetCategories::class, ['type' => $type])->assertOk();

    expect($this->dolibarr->calls[0]['data']['type'])->toBe($type);
})->with(['product', 'supplier', 'customer', 'contact', 'member', 'project', 'actioncomm']);

it('offers the types of the instance version', function (string $version, array $present, array $absent) {
    $this->actAsMcpUser($this->mcpUser(), ['categorie.lire'], new DolibarrVersion($version));

    $types = DolibarrServer::tools()->definition('get_categories')['inputSchema']['properties']['type']['enum'];

    expect($types)->toContain(...$present)->not->toContain(...$absent)->not->toContain('service');
})->with([
    '22' => ['22.0.5', ['product', 'supplier_invoice'], ['propal', 'mo']],
    '23' => ['23.0.3', ['propal', 'project_task'], ['mo']],
    '24' => ['24.0.4', ['propal', 'mo'], ['service']],
]);

it('sorts by an output field through its column', function () {
    DolibarrServer::tool(GetCategories::class, ['sortfield' => 'label', 'sortorder' => 'DESC', 'page' => 2, 'limit' => 5])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['limit' => 5, 'page' => 1, 'sortfield' => 't.label', 'sortorder' => 'DESC']);
});

it('leaves a type code the instance does not know as it is', function () {
    $this->dolibarr->respond('GET', 'categories', [['id' => '1', 'label' => 'X', 'type' => '99', 'fk_parent' => 0]]);

    expect(DolibarrServer::tool(GetCategories::class)->json()['items'][0]['type'])->toBe('99');
});

it('formats the dates of the requested fields', function () {
    $this->dolibarr->respond('GET', 'categories', [['id' => '4', 'date_creation' => 1613088927]]);

    DolibarrServer::tool(GetCategories::class, ['fields' => 'id,date_creation'])
        ->assertSee('{"count":1,"page":1,"items":[{"id":"4","date_creation":"2021-02-12T11:15:27+11:00"}]}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetCategories::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'numeric type' => [['type' => '0'], 'The type argument must be one of: '],
    'product alias' => [['type' => 'service'], 'The type argument must be one of: '],
    'unknown sort field' => [['sortfield' => 'socid'], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('category')->sortFields()) . '.'],
    'limit 0' => [['limit' => 0], 'limit'],
    'unknown argument' => [['query' => 'x'], 'Unknown argument(s): query.'],
]);

it('refuses the requested fields no category carries', function () {
    $this->dolibarr->respond('GET', 'categories', [['id' => '4']]);

    DolibarrServer::tool(GetCategories::class, ['fields' => 'id,bogus'])->assertHasErrors(['Unknown field(s): bogus.']);
});
