<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\GetProjects;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire', 'projet.all.lire']);
});

it('requests the first page of every status sorted by id with the summary properties', function () {
    $this->dolibarr->respond('GET', 'projects', $this->dolibarrFixture('project/list'));

    $page = DolibarrServer::tool(GetProjects::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'projects',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,ref,title,socid,status,public,date_start,date_end,budget_amount',
        ],
    ]])
        ->and($page['count'])->toBe(2)
        ->and($page['items'][0])->toBe([
            'id' => '685',
            'ref' => 'REF-0001',
            'status' => '0',
            'title' => 'Title 1',
            'date_start' => '2026-12-01',
            'date_end' => null,
            'socid' => '1',
            'public' => '0',
            'budget_amount' => null,
        ]);
});

it('filters on a status through its code', function (string $status, string $filter) {
    DolibarrServer::tool(GetProjects::class, ['status' => $status])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sqlfilters'])->toBe($filter);
})->with([
    'draft' => ['draft', '(t.fk_statut:=:0)'],
    'open' => ['open', '(t.fk_statut:=:1)'],
    'closed' => ['closed', '(t.fk_statut:=:2)'],
]);

it('refuses a status outside the enumeration, before calling Dolibarr', function (mixed $status) {
    DolibarrServer::tool(GetProjects::class, ['status' => $status])
        ->assertHasErrors(['The status argument must be one of: draft, open, closed.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['1', 'validated', 'OPEN', '1) or (1:=:1']);

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetProjects::class, ['sortfield' => $field, 'sortorder' => 'DESC', 'page' => 2, 'limit' => 5])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sortfield' => $column, 'sortorder' => 'DESC', 'page' => 1, 'limit' => 5]);
})->with([
    'status' => ['status', 't.fk_statut'],
    'start date' => ['date_start', 't.dateo'],
    'creation date' => ['date_c', 't.datec'],
]);

it('refuses a sort field without a column, listing the accepted ones', function () {
    DolibarrServer::tool(GetProjects::class, ['sortfield' => 't.ref'])
        ->assertHasErrors(['The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('project')->sortFields()) . '.']);
});

it('keeps the private projects of a page when the caller may read every project', function () {
    $this->dolibarr->respond('GET', 'projects', [['id' => '6', 'public' => '0'], ['id' => '4', 'public' => '1']]);

    $page = DolibarrServer::tool(GetProjects::class, ['fields' => 'id,public'])->assertOk()->json();

    expect(array_column($page['items'], 'id'))->toBe(['6', '4'])
        ->and($this->dolibarr->calls)->toHaveCount(1);
});

it('keeps only the private projects Dolibarr lets the caller read otherwise', function () {
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire']);
    $this->dolibarr->respond('GET', 'projects', [
        ['id' => '6', 'ref' => 'PJ-6', 'public' => '0'],
        ['id' => '5', 'ref' => 'PJ-5', 'public' => '1'],
        ['id' => '4', 'ref' => 'PJ-4', 'public' => '0'],
    ])
        ->respond('GET', 'projects/6', new DolibarrApiException('Access not allowed for login jdoe', 403))
        ->respond('GET', 'projects/4', ['id' => '4']);

    $page = DolibarrServer::tool(GetProjects::class, ['fields' => 'ref'])->assertOk()->json();

    expect($page)->toBe(['count' => 2, 'page' => 1, 'items' => [['ref' => 'PJ-5'], ['ref' => 'PJ-4']]])
        ->and($this->dolibarr->calls[0]['data']['properties'])->toBe('ref,id,public')
        ->and(array_column($this->dolibarr->calls, 'path'))->toBe(['projects', 'projects/6', 'projects/4']);
});

it('reports a failure of the visibility check other than a refusal', function () {
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire']);
    $this->dolibarr->respond('GET', 'projects', [['id' => '6', 'public' => '0']])
        ->respond('GET', 'projects/6', new DolibarrApiException('Database error', 503));

    DolibarrServer::tool(GetProjects::class)->assertHasErrors(['Dolibarr refused the request (HTTP 503): Database error']);
});

it('refuses the requested fields no project carries', function () {
    $this->dolibarr->respond('GET', 'projects', [['id' => '6', 'title' => 'A']]);

    DolibarrServer::tool(GetProjects::class, ['fields' => 'id,titel'])->assertHasErrors(['Unknown field(s): titel.']);
});

it('returns an empty page when Dolibarr has no project', function () {
    $this->dolibarr->respond('GET', 'projects', []);

    DolibarrServer::tool(GetProjects::class, ['status' => 'closed'])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
});

it('refuses paging arguments out of bounds and unknown arguments', function (array $arguments, string $message) {
    DolibarrServer::tool(GetProjects::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'limit above the maximum' => [['limit' => 101], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'unknown argument' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
