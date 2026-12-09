<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\GetProjectById;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;
use Tests\Live\Support\RecordingClient;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.lire')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }

    $this->projectId = (int) $this->raw->post('projects', [
        'ref' => 'auto',
        'title' => 'MCP live test projects ' . Str::random(6),
        'date_start' => 1796043600,
        'date_end' => 1806411600,
    ]);
});

afterEach(function () {
    if (isset($this->projectId)) {
        $this->deleteLiveProject($this->projectId);
    }
});

it('refuses to a restricted sales representative a project of another third party', function () {
    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

    if (! is_string($key) || $key === '') {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
    }

    $socids = array_map(trim(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')));
    $outside = (int) collect($this->raw->list('thirdparties', ['limit' => 50, 'properties' => 'id']))->pluck('id')->first(fn(string $id): bool => ! in_array($id, $socids, true));
    $this->raw->put("projects/{$this->projectId}", ['socid' => $outside]);

    $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);
    $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key])->refresh();
    $restricted = app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL'));
    $this->dolibarr = new RecordingClient($restricted);
    app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

    $this->callTool(GetProjectById::class, ['project_id' => $this->projectId])
        ->assertHasErrors(["Project {$this->projectId} belongs to a third party you may not see."]);

    // Dolibarr itself serves the project to that user.
    expect($restricted->get("projects/{$this->projectId}")['id'])->toBe((string) $this->projectId)
        ->and(fn() => $restricted->get("thirdparties/{$outside}"))->toThrow(DolibarrApiException::class);
});

it('returns the project with formatted dates, the submission address left out', function () {
    $project = $this->callTool(GetProjectById::class, ['project_id' => $this->projectId])->assertOk()->json();

    expect($project['id'])->toBe((string) $this->projectId)
        ->and($project)->toMatchArray(['status' => '0', 'public' => '0', 'date_start' => '2026-12-01', 'date_end' => '2027-03-31'])
        ->and($project)->toHaveKeys(['ref', 'title', 'date_c'])
        ->and($project)->not->toHaveKey('ip');
    $this->assertNoRawTimestamps($project, 'project');
});

it('keeps only the requested fields, the submission address when named', function () {
    $project = $this->callTool(GetProjectById::class, ['project_id' => $this->projectId, 'fields' => 'id,ref,date_start,ip'])->assertOk()->json();

    expect(array_keys($project))->toBe(['id', 'ref', 'date_start', 'ip']);
});

it('refuses the fields the project does not carry', function () {
    $this->callTool(GetProjectById::class, ['project_id' => $this->projectId, 'fields' => 'ref,nom,bogus'])->assertHasErrors(['Unknown field(s): nom, bogus.']);
});

it('reports a project Dolibarr does not have', function () {
    $this->callTool(GetProjectById::class, ['project_id' => 99999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProjectById::class, $arguments, $message);
})->with([
    'missing' => [[], 'project id'],
    'zero' => [['project_id' => 0], 'project id'],
    'negative' => [['project_id' => -1], 'project id'],
    'reference' => [['project_id' => 'PJ2607-0001'], 'project id'],
    'fraction' => [['project_id' => 1.5], 'project id'],
    'unknown argument' => [['project_id' => 1, 'ref' => 'x'], 'Unknown argument(s): ref.'],
]);
