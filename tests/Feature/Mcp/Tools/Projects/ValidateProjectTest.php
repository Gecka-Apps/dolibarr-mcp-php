<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\ValidateProject;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.lire', 'projet.creer', 'societe.client.voir']);
    $this->project = $this->dolibarrFixture('project/detail');
    $this->dolibarr->respond('GET', 'projects/6', $this->project)
        ->respond('POST', 'projects/6/validate', ['success' => ['code' => 200, 'message' => 'Project validated']]);
});

it('is a write tool reading the project first', function () {
    expect(app(ValidateProject::class)->category())->toBe(ToolCategory::Write)
        ->and(app(ValidateProject::class)->requiredRights())->toBe(['projet.lire', 'projet.creer']);
});

it('validates a draft project and returns it as Dolibarr reads it afterwards', function () {
    $project = DolibarrServer::tool(ValidateProject::class, ['project_id' => 6])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'projects/6', 'data' => []],
        ['method' => 'POST', 'path' => 'projects/6/validate', 'data' => ['notrigger' => 0]],
        ['method' => 'GET', 'path' => 'projects/6', 'data' => []],
    ])
        ->and(array_keys($project))->toEqualCanonicalizing(array_intersect(EntityDefinition::of('project')->standard(), array_keys($this->project)))
        ->and($project['id'])->toBe('685');
});

it('refuses a project that is not a draft, without validating', function (string $status) {
    $this->dolibarr->respond('GET', 'projects/6', [...$this->project, 'status' => $status, 'statut' => $status]);

    DolibarrServer::tool(ValidateProject::class, ['project_id' => 6])
        ->assertHasErrors(["Project {$this->project['ref']} is not a draft (status {$status}): only a draft can be validated."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['open' => '1', 'closed' => '2']);

it('refuses the project of a third party a restricted caller may not see, before validating', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.lire', 'projet.creer']);
    $this->dolibarr->respond('GET', 'projects/6', [...$this->project, 'socid' => '7'])
        ->respond('GET', 'thirdparties/7', new DolibarrApiException('Access not allowed for login jdoe', 403));

    DolibarrServer::tool(ValidateProject::class, ['project_id' => 6])
        ->assertHasErrors(['Project 6 belongs to a third party you may not see.']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['projects/6', 'thirdparties/7']);
});

it('reports a project that does not exist or is private to others', function () {
    $this->dolibarr->respond('GET', 'projects/6', new DolibarrApiException('Not Found: Project not found', 404));

    DolibarrServer::tool(ValidateProject::class, ['project_id' => 6])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Project not found']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(ValidateProject::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing id' => [[], 'project id'],
    'zero' => [['project_id' => 0], 'project id'],
    'reference' => [['project_id' => 'PJ2601-0001'], 'project id'],
    'status argument' => [['project_id' => 6, 'status' => 1], 'Unknown argument(s): status.'],
]);
