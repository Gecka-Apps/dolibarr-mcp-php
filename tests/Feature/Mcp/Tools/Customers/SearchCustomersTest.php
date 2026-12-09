<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\SearchCustomers;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['societe.lire']);
});

it('searches the customers by name and alias with the standard properties', function () {
    $this->dolibarr->respond('GET', 'thirdparties', $this->dolibarrFixture('customer/search'));

    $page = DolibarrServer::tool(SearchCustomers::class, ['query' => 'acme'])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'thirdparties',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => implode(',', EntityDefinition::of('customer')->standard()),
            'sqlfilters' => "(t.client:>:0) and ((t.nom:like:'%acme%') or (t.name_alias:like:'%acme%'))",
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['page'])->toBe(1)
        ->and(array_keys($page['items'][0]))->each->toBeIn(EntityDefinition::of('customer')->standard())
        ->and($page['items'][0]['date_creation'])->toBe('2026-02-11T17:00:19+11:00');
});

it('keeps caller text from shaping the filter and matches wildcards literally', function (string $query, string $value) {
    DolibarrServer::tool(SearchCustomers::class, ['query' => $query])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])
        ->toBe("(t.client:>:0) and ((t.nom:like:'%{$value}%') or (t.name_alias:like:'%{$value}%'))");
})->with([
    'apostrophe' => ["O'Brien", 'O_Brien'],
    'criterion injection' => ["zzzq') or (t.rowid:>:0) or (t.nom:like:'zzzq", 'zzzq__ or _t.rowid:>:0_ or _t.nom:like:_zzzq'],
    'percent' => ['100%', '100\\%'],
    'underscore' => ['a_b', 'a\\_b'],
    'double quote' => ['say "hi"', 'say _hi_'],
    'control character' => ["a\tb", 'a_b'],
    'substitution variable' => ['__NOW__', '\\_\\_NOW\\_\\_'],
    'backslash' => ['C:\\temp', 'C:\\\\temp'],
    'surrounding spaces' => ['  Acme SARL ', 'Acme SARL'],
]);

it('pages and sorts like the list tools', function () {
    DolibarrServer::tool(SearchCustomers::class, ['query' => 'acme', 'limit' => 5, 'page' => 3, 'sortfield' => 'name', 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 5,
        'page' => 2,
        'sortfield' => 't.nom',
        'sortorder' => 'DESC',
    ]);
});

it('narrows the request and the result to the requested fields', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => '7', 'name' => 'Acme', 'webservices_key' => 'secret']]);

    DolibarrServer::tool(SearchCustomers::class, ['query' => 'acme', 'fields' => 'id,name'])
        ->assertSee('{"count":1,"page":1,"items":[{"id":"7","name":"Acme"}]}');

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,name');
});

it('refuses the requested fields no customer carries', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => '7', 'name' => 'Acme']]);

    DolibarrServer::tool(SearchCustomers::class, ['query' => 'acme', 'fields' => 'id,nom'])
        ->assertHasErrors(['Unknown field(s): nom.']);
});

it('returns an empty page when Dolibarr finds no customer', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('Not Found: No customers found', 404));

    DolibarrServer::tool(SearchCustomers::class, ['query' => 'nothing'])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SearchCustomers::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no query' => [[], 'query'],
    'empty query' => [['query' => ''], 'query'],
    'blank query' => [['query' => '   '], 'query'],
    'query longer than a name' => [['query' => str_repeat('x', 129)], 'query'],
    'query as a number' => [['query' => 42], 'query'],
    'limit 0' => [['query' => 'a', 'limit' => 0], 'limit'],
    'sort field outside the list' => [['query' => 'a', 'sortfield' => 't.nom'], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('customer')->sortFields()) . '.'],
    'unknown argument' => [['query' => 'a', 'mode' => 0], 'Unknown argument(s): mode. Accepted: query, limit, page, fields, sortfield, sortorder.'],
]);

it('turns a Dolibarr failure into an error result', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('Error when validating parameter sqlfilters', 400));

    DolibarrServer::tool(SearchCustomers::class, ['query' => 'acme'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 400): Error when validating parameter sqlfilters']);
});
