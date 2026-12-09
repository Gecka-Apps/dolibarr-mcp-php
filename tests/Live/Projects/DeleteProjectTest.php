<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\DeleteProject;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;
use Tests\Live\Support\RecordingClient;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.supprimer')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }
});

it('deletes a project with its contacts, checks it is gone and tells which one it was', function () {
    $title = 'MCP live test projects ' . Str::random(8);
    $id = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => $title]);
    $ref = $this->raw->get("projects/{$id}")['ref'];

    if (McpContext::current()->version->atLeast('23')) {
        $this->raw->post("projects/{$id}/contacts", ['fk_socpeople' => McpContext::current()->identity->id, 'type_contact' => 'PROJECTLEADER', 'source' => 'internal']);
    }

    try {
        $response = $this->callTool(DeleteProject::class, ['project_id' => $id]);
    } finally {
        $this->deleteLiveProject($id);
    }

    // A deletion Dolibarr rolls back under concurrent writes is reported,
    // not taken for a success.
    if ($response->json() === null) {
        $response->assertHasErrors(["Dolibarr answered that project {$id} was deleted, but it still exists"]);

        return;
    }

    expect($response->assertOk()->json())->toBe(['deleted' => ['id' => (string) $id, 'ref' => $ref, 'title' => $title]])
        ->and(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE', 'GET']);
});

it('refuses to a restricted sales representative the project of another third party, which Dolibarr would delete', function () {
    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

    if (! is_string($key) || $key === '') {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
    }

    $socids = array_map(trim(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')));
    $outside = (int) collect($this->raw->list('thirdparties', ['limit' => 50, 'properties' => 'id']))->pluck('id')->first(fn(string $id): bool => ! in_array($id, $socids, true));
    $id = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => 'MCP live test projects ' . Str::random(8), 'socid' => $outside]);

    try {
        $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);
        $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key, 'can_delete' => true])->refresh();
        $restricted = app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL'));
        $this->dolibarr = new RecordingClient($restricted);
        app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

        $this->callTool(DeleteProject::class, ['project_id' => $id])->assertHasErrors(["Project {$id} belongs to a third party you may not see."]);

        expect($this->raw->get("projects/{$id}")['id'])->toBe((string) $id)
            ->and($restricted->get("projects/{$id}")['id'])->toBe((string) $id, 'Dolibarr now refuses the project to the restricted user itself.');
    } finally {
        $this->deleteLiveProject($id);
    }
});

it('reports a project Dolibarr does not have', function () {
    $this->callTool(DeleteProject::class, ['project_id' => 99999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteProject::class, $arguments, $message);
})->with([
    'missing' => [[], 'project id'],
    'zero' => [['project_id' => 0], 'project id'],
    'negative' => [['project_id' => -7], 'project id'],
    'list' => [['project_id' => '1,2'], 'project id'],
    'reference' => [['project_id' => 'PJ2607-0001'], 'project id'],
    'unknown argument' => [['project_id' => 1, 'force' => true], 'Unknown argument(s): force.'],
]);
