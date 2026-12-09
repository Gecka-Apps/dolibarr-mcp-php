<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\UpdateProject;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['projet.creer', 'societe.client.voir']);
    $this->dolibarr->respond('PUT', 'projects/6', $this->dolibarrFixture('project/detail'));
});

it('sends only the given fields and returns the project in the standard shape', function () {
    $project = DolibarrServer::tool(UpdateProject::class, [
        'project_id' => 6,
        'title' => 'Website v2',
        'date_end' => '2027-03-31',
        'opp_amount' => 1500.5,
        'opp_percent' => 40,
    ])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'PUT',
        'path' => 'projects/6',
        'data' => ['title' => 'Website v2', 'opp_amount' => 1500.5, 'opp_percent' => 40, 'date_end' => 1806411600],
    ]])
        ->and(array_keys($project))->toEqualCanonicalizing(array_intersect(EntityDefinition::of('project')->standard(), array_keys($this->dolibarrFixture('project/detail'))))
        ->and($project['date_start'])->toBe('2026-12-01');
});

it('refuses a call without anything to change', function () {
    DolibarrServer::tool(UpdateProject::class, ['project_id' => 6])
        ->assertHasErrors(['Nothing to change: give at least one of title, description, date_start, date_end, opp_amount, opp_percent.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses the fields that bypass the workflow or cannot be checked, and invalid values', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateProject::class, ['project_id' => 6, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'status' => [['status' => 2], 'Unknown argument(s): status.'],
    'opportunity status' => [['opp_status' => 3], 'Unknown argument(s): opp_status.'],
    'third party' => [['socid' => 3], 'Unknown argument(s): socid.'],
    'probability above 100' => [['opp_percent' => 101], 'opp percent'],
    'negative amount' => [['opp_amount' => -1], 'opp amount'],
    'end before start' => [['date_start' => '2027-01-02', 'date_end' => '2027-01-01'], 'The end date comes before the start date.'],
    'title longer than its column' => [['title' => str_repeat('x', 256)], 'title'],
]);

it('reports a project Dolibarr does not have', function () {
    $this->dolibarr->respond('PUT', 'projects/9', new DolibarrApiException('Not Found: Project not found', 404));

    DolibarrServer::tool(UpdateProject::class, ['project_id' => 9, 'title' => 'X'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Project not found']);
});
