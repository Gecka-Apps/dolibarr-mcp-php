<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\CreateProject;
use App\Mcp\Tools\Projects\GetProjectById;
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

    $this->created = [];

    // Create a project through the tool and remember it for deletion.
    $this->create = function (array $arguments): int {
        $result = $this->callTool(CreateProject::class, $arguments)->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->created[] = $result['id'];

        return $result['id'];
    };

    // Drop the right to see every third party from the caller.
    $this->restrictToOwnThirdParties = function (): void {
        $context = McpContext::current();
        $identity = $context->identity;
        $restricted = new DolibarrIdentity($identity->id, $identity->login, $identity->name, $identity->email, $identity->admin, array_values(array_diff($identity->rights, ['societe.client.voir'])));
        app()->instance(McpContext::class, new McpContext($context->user, $restricted, $context->client, $context->version));
    };
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->deleteLiveProject($id);
    }
});

it('creates a numbered private draft from a title', function () {
    $title = 'MCP live test projects ' . Str::random(8);
    $stored = $this->raw->get('projects/' . ($this->create)(['title' => $title]));

    expect($stored)->toMatchArray(['title' => $title, 'status' => '0', 'public' => '0'])
        ->and($stored['ref'])->toBeString()->not->toBe('auto')->not->toBe('');
});

it('stores every field, the dates as calendar dates of the server zone', function () {
    $socid = (int) $this->raw->list('thirdparties', ['limit' => 1, 'properties' => 'id'])[0]['id'];
    $ref = 'MCPLIVE-' . Str::upper(Str::random(6));
    $id = ($this->create)([
        'title' => 'MCP live test projects ' . Str::random(8),
        'ref' => $ref,
        'description' => "Line one\nLine two",
        'socid' => $socid,
        'public' => true,
        'date_start' => '2026-12-01',
        'date_end' => '2027-03-31',
    ]);

    $stored = $this->raw->get("projects/{$id}");
    $this->assertConfiguredZoneMatches($stored, ['date_start', 'date_end']);

    expect($stored)->toMatchArray(['ref' => $ref, 'description' => "Line one\nLine two", 'socid' => (string) $socid, 'public' => '1', 'status' => '0'])
        ->and($this->callTool(GetProjectById::class, ['project_id' => $id, 'fields' => 'date_start,date_end'])->json())
        ->toBe(['date_start' => '2026-12-01', 'date_end' => '2027-03-31']);
});

it('reads the third party first for a caller restricted to their own third parties', function () {
    ($this->restrictToOwnThirdParties)();
    $socid = (int) $this->raw->list('thirdparties', ['limit' => 1, 'properties' => 'id'])[0]['id'];

    ($this->create)(['title' => 'MCP live test projects ' . Str::random(8), 'socid' => $socid]);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(["thirdparties/{$socid}", 'projects']);
});

it('refuses a missing third party for a restricted caller before creating anything', function () {
    ($this->restrictToOwnThirdParties)();

    $this->callTool(CreateProject::class, ['title' => 'MCP live test projects', 'socid' => 99999999])
        ->assertHasErrors(['Third party 99999999 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('lets a restricted sales representative create projects for their own third parties only', function () {
    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

    if (! is_string($key) || $key === '') {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
    }

    $socids = array_map(trim(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')));
    $outside = (int) collect($this->raw->list('thirdparties', ['limit' => 50, 'properties' => 'id']))->pluck('id')->first(fn(string $id): bool => ! in_array($id, $socids, true));

    $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);
    $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key, 'can_write' => true])->refresh();
    $this->dolibarr = new RecordingClient(app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL')));
    app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

    $this->callTool(CreateProject::class, ['title' => 'MCP live test projects', 'socid' => $outside])
        ->assertHasErrors(["Third party {$outside} does not exist or is not visible to you."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);

    $id = ($this->create)(['title' => 'MCP live test projects ' . Str::random(8), 'socid' => (int) $socids[0]]);

    expect($this->raw->get("projects/{$id}")['socid'])->toBe($socids[0]);
});

it('reports the refusal of a missing third party for an unrestricted caller', function () {
    $before = count($this->raw->list('projects', ['limit' => 100, 'properties' => 'id']));

    $this->callTool(CreateProject::class, ['title' => 'MCP live test projects', 'socid' => 99999999])->assertHasErrors(['Dolibarr refused the request']);

    expect(count($this->raw->list('projects', ['limit' => 100, 'properties' => 'id'])))->toBe($before);
});

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateProject::class, $arguments, $message);
})->with([
    'no title' => [['description' => 'x'], 'title'],
    'empty title' => [['title' => ''], 'title'],
    'blank title' => [['title' => '   '], 'title'],
    'title longer than the column' => [['title' => str_repeat('x', 256)], 'title'],
    'ref longer than the column' => [['title' => 'MCP live test', 'ref' => str_repeat('x', 51)], 'ref'],
    'third party 0' => [['title' => 'MCP live test', 'socid' => 0], 'socid'],
    'third party name' => [['title' => 'MCP live test', 'socid' => 'Acme'], 'socid'],
    'public as text' => [['title' => 'MCP live test', 'public' => 'yes'], 'public'],
    'timestamp date' => [['title' => 'MCP live test', 'date_start' => 1796043600], 'date start'],
    'French date' => [['title' => 'MCP live test', 'date_start' => '01/12/2026'], 'date start'],
    'impossible date' => [['title' => 'MCP live test', 'date_end' => '2027-02-30'], 'date end'],
    'end before start' => [['title' => 'MCP live test', 'date_start' => '2027-01-02', 'date_end' => '2027-01-01'], 'The end date comes before the start date.'],
    'status' => [['title' => 'MCP live test', 'status' => 1], 'Unknown argument(s): status.'],
    'opportunity status' => [['title' => 'MCP live test', 'opp_status' => 1], 'Unknown argument(s): opp_status.'],
]);
