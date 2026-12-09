<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\SearchProjects;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire', 'projet.all.lire']);
});

it('searches the reference and the title with the standard properties', function () {
    $this->dolibarr->respond('GET', 'projects', $this->dolibarrFixture('project/list'));

    $result = DolibarrServer::tool(SearchProjects::class, ['query' => 'Maintenance'])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'projects',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.ref',
            'sortorder' => 'ASC',
            'sqlfilters' => "((t.ref:like:'%Maintenance%') or (t.title:like:'%Maintenance%'))",
            'properties' => 'id,ref,title,description,socid,status,public,date_start,date_end,date_close,budget_amount,usage_opportunity,opp_status,opp_amount,opp_percent,note_public,date_c,date_m',
        ],
    ]])
        ->and($result['count'])->toBe(2)
        ->and($result['items'][0])->toMatchArray(['id' => '685', 'ref' => 'REF-0001', 'date_start' => '2026-12-01']);
});

it('escapes the wildcards and asks for one page', function () {
    $this->dolibarr->respond('GET', 'projects', [['id' => '1', 'ref' => 'PJ-1', 'title' => 'Audit 50%_x']]);

    $result = DolibarrServer::tool(SearchProjects::class, ['query' => ' 50%_x ', 'limit' => 5, 'fields' => 'id'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 5,
        'sqlfilters' => "((t.ref:like:'%50\\%\\_x%') or (t.title:like:'%50\\%\\_x%'))",
        'properties' => 'id',
    ])
        ->and($result['items'])->toBe([['id' => '1']]);
});

it('turns quotes and parentheses into a wildcard and keeps the literal matches', function (string $query, string $pattern) {
    $this->dolibarr->respond('GET', 'projects', [
        ['id' => '1', 'ref' => 'PJ-1', 'title' => "Audit d'été"],
        ['id' => '2', 'ref' => 'PJ-2', 'title' => 'Audit dXété'],
        ['id' => '3', 'ref' => 'A(B)C', 'title' => 'Other'],
        ['id' => '4', 'ref' => 'AXBYC', 'title' => 'Other'],
    ]);

    $result = DolibarrServer::tool(SearchProjects::class, ['query' => $query, 'limit' => 5, 'fields' => 'id'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 100,
        'sqlfilters' => "((t.ref:like:'%{$pattern}%') or (t.title:like:'%{$pattern}%'))",
        'properties' => 'id,ref,title',
    ])
        ->and($result['items'])->toHaveCount(1);
})->with([
    'apostrophe, ignoring accents' => ["D'ETE", 'D_ETE'],
    'parentheses' => ['A(B)C', 'A_B_C'],
]);

it('cannot be steered into another criterion', function () {
    $this->dolibarr->respond('GET', 'projects', [['id' => '1', 'ref' => 'PJ-1', 'title' => 'Nothing alike']]);

    $result = DolibarrServer::tool(SearchProjects::class, ['query' => "zz') or (t.rowid:>:0) or (t.ref:like:'zz"])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])
        ->toBe("((t.ref:like:'%zz__ or _t.rowid:>:0_ or _t.ref:like:_zz%') or (t.title:like:'%zz__ or _t.rowid:>:0_ or _t.ref:like:_zz%'))")
        ->and($result['count'])->toBe(0);
});

it('stops at the limit', function () {
    $this->dolibarr->respond('GET', 'projects', [['id' => '1', 'ref' => 'A(1'], ['id' => '2', 'ref' => 'A(2'], ['id' => '3', 'ref' => 'A(3']]);

    $result = DolibarrServer::tool(SearchProjects::class, ['query' => 'A(', 'limit' => 2, 'fields' => 'id'])->json();

    expect($result)->toBe(['count' => 2, 'items' => [['id' => '1'], ['id' => '2']]]);
});

it('leaves out the private projects Dolibarr does not let the caller read', function () {
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire']);
    $this->dolibarr->respond('GET', 'projects', [['id' => '6', 'ref' => 'PJ-6', 'public' => '0'], ['id' => '4', 'ref' => 'PJ-4', 'public' => '1']])
        ->respond('GET', 'projects/6', new DolibarrApiException('Forbidden', 403));

    $result = DolibarrServer::tool(SearchProjects::class, ['query' => 'PJ', 'fields' => 'ref'])->assertOk()->json();

    expect($result)->toBe(['count' => 1, 'items' => [['ref' => 'PJ-4']]])
        ->and($this->dolibarr->calls[0]['data']['properties'])->toBe('ref,id,public');
});

it('refuses a missing, empty or too long text and unknown arguments', function (array $arguments, string $message) {
    DolibarrServer::tool(SearchProjects::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[], 'query'],
    'empty' => [['query' => ''], 'query'],
    'too long' => [['query' => str_repeat('x', 256)], 'query'],
    'limit 0' => [['query' => 'x', 'limit' => 0], 'limit'],
    'page' => [['query' => 'x', 'page' => 2], 'Unknown argument(s): page.'],
]);
