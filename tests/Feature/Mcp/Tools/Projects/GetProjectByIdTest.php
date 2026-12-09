<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\GetProjectById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'projects/6', $this->dolibarrFixture('project/detail'));
});

it('reads the project in a single call, dates formatted', function () {
    $project = DolibarrServer::tool(GetProjectById::class, ['project_id' => 6])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'projects/6', 'data' => []]])
        ->and($project)->toMatchArray([
            'id' => '685',
            'ref' => 'REF-0001',
            'title' => 'Title 1',
            'status' => '0',
            'date_start' => '2026-12-01',
            'date_end' => null,
        ])
        ->and($project['date_c'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+11:00$/');
});

it('leaves out the submission address unless it is named', function () {
    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6])->assertOk()->assertDontSee('"ip"');

    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6, 'fields' => 'id,ip'])->assertSee('{"id":"685","ip":null}');
});

it('shapes the project to the requested fields and refuses unknown ones', function () {
    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6, 'fields' => 'ref,date_start'])
        ->assertSee('{"ref":"REF-0001","date_start":"2026-12-01"}');

    DolibarrServer::tool(GetProjectById::class, ['project_id' => 6, 'fields' => 'ref,nom'])
        ->assertHasErrors(['Unknown field(s): nom.']);
});

it('reports a project Dolibarr refuses or does not have', function (int $status, string $message) {
    $this->dolibarr->respond('GET', 'projects/9', new DolibarrApiException($message, $status));

    DolibarrServer::tool(GetProjectById::class, ['project_id' => 9])
        ->assertHasErrors(["Dolibarr refused the request (HTTP {$status}): {$message}"]);
})->with([
    'missing' => [404, 'Not Found: Project with supplied id not found'],
    'private' => [403, 'Forbidden: Access not allowed for login jdoe'],
]);

it('refuses an id that cannot exist', function (array $arguments) {
    DolibarrServer::tool(GetProjectById::class, $arguments)->assertHasErrors(['project id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing' => [[]],
    'zero' => [['project_id' => 0]],
    'reference' => [['project_id' => 'PJ2607-0001']],
]);
