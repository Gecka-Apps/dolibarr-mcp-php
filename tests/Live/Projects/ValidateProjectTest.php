<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\ValidateProject;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;
use Tests\Live\Support\RecordingClient;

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

it('validates a draft project and returns it open', function () {
    $project = $this->callTool(ValidateProject::class, ['project_id' => $this->projectId])->assertOk()->json();

    expect($project)->toMatchArray(['id' => (string) $this->projectId, 'status' => '1'])
        ->and(array_diff(array_keys($project), EntityDefinition::of('project')->standard()))->toBe([])
        ->and($this->raw->get("projects/{$this->projectId}")['status'])->toBe('1')
        ->and(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(["GET projects/{$this->projectId}", "POST projects/{$this->projectId}/validate", "GET projects/{$this->projectId}"]);
    $this->assertNoRawTimestamps($project, 'project');
});

it('refuses a project that is already open, without calling the validation', function () {
    $this->raw->post("projects/{$this->projectId}/validate", ['notrigger' => 0]);
    $ref = $this->raw->get("projects/{$this->projectId}")['ref'];

    $this->callTool(ValidateProject::class, ['project_id' => $this->projectId])
        ->assertHasErrors(["Project {$ref} is not a draft (status 1): only a draft can be validated."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports a project that does not exist', function () {
    $this->callTool(ValidateProject::class, ['project_id' => 999999999])->assertHasErrors(['HTTP 404']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(ValidateProject::class, $arguments, $message);
})->with([
    'missing id' => [[], 'project id'],
    'zero' => [['project_id' => 0], 'project id'],
    'negative' => [['project_id' => -3], 'project id'],
    'reference' => [['project_id' => 'PJ2601-0001'], 'project id'],
    'float' => [['project_id' => 1.5], 'project id'],
    'status' => [['project_id' => 1, 'status' => 1], 'Unknown argument(s): status.'],
]);

it('refuses to a restricted sales representative a project of another third party', function () {
    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

    if (! is_string($key) || $key === '') {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
    }

    $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);

    if (! $identity->hasRights(['projet.lire', 'projet.creer']) || $identity->hasRight('societe.client.voir')) {
        $this->markTestSkipped('The user of DOLIBARR_LIVE_RESTRICTED_KEY cannot create projects, or sees every third party.');
    }

    $socids = array_map(trim(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')));
    $outside = (int) collect($this->raw->list('thirdparties', ['limit' => 50, 'properties' => 'id']))->pluck('id')->first(fn(string $id): bool => ! in_array($id, $socids, true));
    $this->raw->put("projects/{$this->projectId}", ['socid' => $outside, 'public' => 1]);

    $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key, 'can_write' => true])->refresh();
    $this->dolibarr = new RecordingClient(app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL')));
    app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

    $this->callTool(ValidateProject::class, ['project_id' => $this->projectId])
        ->assertHasErrors(["Project {$this->projectId} belongs to a third party you may not see."]);

    expect($this->raw->get("projects/{$this->projectId}")['status'])->toBe('0')
        ->and(array_column($this->dolibarr->calls, 'method'))->not->toContain('POST');
});
