<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\UpdateProject;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.creer')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }

    $this->projectId = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => 'MCP live test projects ' . Str::random(8)]);
});

afterEach(function () {
    if (isset($this->projectId)) {
        $this->deleteLiveProject($this->projectId);
    }
});

it('changes the given fields only and returns the project in the standard shape', function () {
    $before = $this->raw->get("projects/{$this->projectId}");

    $project = $this->callTool(UpdateProject::class, [
        'project_id' => $this->projectId,
        'title' => 'MCP live test projects renamed',
        'description' => 'Updated',
        'date_start' => '2026-12-01',
        'date_end' => '2027-03-31',
        'opp_amount' => 1500.5,
        'opp_percent' => 40,
    ])->assertOk()->json();

    $stored = $this->raw->get("projects/{$this->projectId}");

    expect(array_diff(array_keys($project), EntityDefinition::of('project')->standard()))->toBe([])
        ->and($project)->toMatchArray(['title' => 'MCP live test projects renamed', 'date_start' => '2026-12-01', 'date_end' => '2027-03-31'])
        ->and($stored)->toMatchArray(['description' => 'Updated', 'ref' => $before['ref'], 'status' => $before['status'], 'public' => $before['public']])
        ->and((float) $stored['opp_amount'])->toBe(1500.5)
        ->and((float) $stored['opp_percent'])->toBe(40.0);
    $this->assertNoRawTimestamps($project, 'project');
    $this->assertConfiguredZoneMatches($stored, ['date_start', 'date_end']);
});

it('leaves the other fields as they were', function () {
    $this->callTool(UpdateProject::class, ['project_id' => $this->projectId, 'date_start' => '2026-12-01'])->assertOk();
    $this->callTool(UpdateProject::class, ['project_id' => $this->projectId, 'title' => 'MCP live test projects again'])->assertOk();

    expect($this->raw->get("projects/{$this->projectId}"))->toMatchArray(['title' => 'MCP live test projects again'])
        ->and($this->callTool(UpdateProject::class, ['project_id' => $this->projectId, 'description' => 'x'])->json()['date_start'])->toBe('2026-12-01');
});

it('reports a project Dolibarr does not have', function () {
    $this->callTool(UpdateProject::class, ['project_id' => 99999999, 'title' => 'x'])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateProject::class, ['project_id' => $this->projectId, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change: give at least one of title, description, date_start, date_end, opp_amount, opp_percent.'],
    'status' => [['status' => 1], 'Unknown argument(s): status.'],
    'opportunity status' => [['opp_status' => 2], 'Unknown argument(s): opp_status.'],
    'third party' => [['socid' => 1], 'Unknown argument(s): socid.'],
    'visibility' => [['public' => 1], 'Unknown argument(s): public.'],
    'empty title' => [['title' => ''], 'title'],
    'probability above 100' => [['opp_percent' => 150], 'opp percent'],
    'negative probability' => [['opp_percent' => -5], 'opp percent'],
    'negative amount' => [['opp_amount' => -1], 'opp amount'],
    'amount as text' => [['opp_amount' => 'a lot'], 'opp amount'],
    'end before start' => [['date_start' => '2027-01-02', 'date_end' => '2027-01-01'], 'The end date comes before the start date.'],
    'impossible date' => [['date_start' => '2027-13-01'], 'date start'],
]);

it('refuses an id that cannot exist before calling Dolibarr', function (mixed $id) {
    $this->assertRefusedLocally(UpdateProject::class, ['project_id' => $id, 'title' => 'x'], 'project id');
})->with([0, -1, 'PJ-1']);
