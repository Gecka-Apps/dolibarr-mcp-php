<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Categories\SearchCategories;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['categorie.lire']);
});

it('searches the labels containing the text, in the standard tier, with type names', function () {
    $this->dolibarr->respond('GET', 'categories', $this->dolibarrFixture('category/product-categories'));

    $page = DolibarrServer::tool(SearchCategories::class, ['query' => 'web', 'type' => 'product'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data'])->toBe([
        'limit' => 20,
        'sortfield' => 't.rowid',
        'sortorder' => 'ASC',
        'properties' => implode(',', EntityDefinition::of('category')->standard()),
        'sqlfilters' => "(t.label:like:'%web%')",
        'type' => 'product',
    ])
        ->and($page['items'][0]['type'])->toBe('product')
        ->and($page['items'][0])->not->toHaveKey('entity');
});

it('searches every type when none is given', function () {
    DolibarrServer::tool(SearchCategories::class, ['query' => 'SMS'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->not->toHaveKey('type');
});

it('matches the caller text literally and cannot be steered into the filter', function (string $text, string $filter) {
    DolibarrServer::tool(SearchCategories::class, ['query' => $text])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe($filter);
})->with([
    'wildcards' => ['50%_off', "(t.label:like:'%50\\%\\_off%')"],
    'parentheses' => ['Point de Vente (PdV)', "(t.label:like:'%Point de Vente _PdV_%')"],
    'criterion injection' => ["') or (t.rowid:>:0", "(t.label:like:'%__ or _t.rowid:>:0%')"],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SearchCategories::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing text' => [[], 'query'],
    'blank text' => [['query' => '  '], 'query'],
    'text too long' => [['query' => str_repeat('x', 181)], 'query'],
    'numeric type' => [['query' => 'x', 'type' => '2'], 'The type argument must be one of: '],
    'unknown argument' => [['query' => 'x', 'label' => 'y'], 'Unknown argument(s): label.'],
]);
