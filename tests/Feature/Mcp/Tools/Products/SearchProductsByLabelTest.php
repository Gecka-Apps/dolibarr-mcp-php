<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Products\SearchProductsByLabel;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['produit.lire']);
});

it('searches the labels containing the text, in the standard tier', function () {
    $this->dolibarr->respond('GET', 'products', $this->dolibarrFixture('product/search'));

    $page = DolibarrServer::tool(SearchProductsByLabel::class, ['query' => 'Hébergement web'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data'])->toBe([
        'limit' => 20,
        'sortfield' => 't.rowid',
        'sortorder' => 'ASC',
        'properties' => implode(',', EntityDefinition::of('product')->standard()),
        'sqlfilters' => "(t.label:like:'%Hébergement web%')",
    ])
        ->and($page['count'])->toBe(3)
        ->and(array_keys($page['items'][0]))->toEqualCanonicalizing(EntityDefinition::of('product')->standard());
});

it('matches the caller text literally and cannot be steered into the filter', function (string $text, string $filter) {
    DolibarrServer::tool(SearchProductsByLabel::class, ['query' => $text])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe($filter);
})->with([
    'percent sign' => ['100%', "(t.label:like:'%100\\%%')"],
    'underscore' => ['a_b', "(t.label:like:'%a\\_b%')"],
    'apostrophe' => ["d'intervention", "(t.label:like:'%d_intervention%')"],
    'parentheses' => ['Point de Vente (PdV)', "(t.label:like:'%Point de Vente _PdV_%')"],
    'substitution keyword' => ['__NOW__', "(t.label:like:'%\\_\\_NOW\\_\\_%')"],
]);

it('refuses a missing, blank or too long text before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(SearchProductsByLabel::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'query'],
    'blank' => [['query' => ' '], 'query'],
    'too long' => [['query' => str_repeat('x', 256)], 'query'],
    'label_search instead of query' => [['label_search' => 'x'], 'Unknown argument(s): label_search.'],
]);
