<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\GetProjects;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;
use Tests\Live\Support\RecordingClient;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

/** Project status code of each value of the status filter. */
const LIVE_GET_PROJECTS_STATUSES = ['draft' => '0', 'open' => '1', 'closed' => '2'];

/** Sortable project fields holding text. */
const LIVE_GET_PROJECTS_TEXT_FIELDS = ['ref', 'title'];

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.lire')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }

    // Four projects, of every status and visibility, with dates and budgets
    // that differ so every sort has something to order, the dates being
    // midnight in Pacific/Noumea. The closed one is
    // closed by writing its status, which only the test data needs.
    $this->created = [];
    $tag = 'MCP live test projects ' . Str::random(6);
    $definitions = [
        ['title' => "{$tag} A", 'public' => 1, 'date_start' => 1796043600, 'date_end' => 1806411600, 'budget_amount' => 1000, 'opp_amount' => 10, 'opp_percent' => 10],
        ['title' => "{$tag} B", 'public' => 0, 'date_start' => 1788094800, 'budget_amount' => 2500, 'opp_amount' => 30, 'opp_percent' => 50],
        ['title' => "{$tag} C", 'public' => 1, 'date_start' => 1799931600,'budget_amount' => 300],
        ['title' => "{$tag} D", 'public' => 0, 'budget_amount' => 0],
    ];

    foreach ($definitions as $definition) {
        $this->created[] = (int) $this->raw->post('projects', ['ref' => 'auto', ...$definition]);
    }

    $this->raw->post("projects/{$this->created[2]}/validate");
    $this->raw->post("projects/{$this->created[3]}/validate");
    $this->raw->put("projects/{$this->created[3]}", ['status' => 2]);
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->deleteLiveProject($id);
    }
});

it('returns a page of projects in the summary shape, with calendar dates', function () {
    $page = $this->callTool(GetProjects::class)->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $project) {
        expect(array_diff(array_keys($project), EntityDefinition::of('project')->summary()))->toBe([]);
        $this->assertNoRawTimestamps($project, 'project');
    }
});

it('writes the start and end dates in the configured zone, which matches Dolibarr', function () {
    foreach ($this->raw->list('projects', ['limit' => 50, 'properties' => 'id,date_start,date_end']) as $project) {
        $this->assertConfiguredZoneMatches($project, ['date_start', 'date_end']);
    }
});

it('filters on every status', function (string $status, array $positions) {
    $page = $this->callTool(GetProjects::class, ['status' => $status, 'limit' => 100, 'fields' => 'id,status'])->assertOk()->json();
    $ids = array_column($page['items'], 'id');

    expect(array_values(array_unique(array_column($page['items'], 'status'))))->toBe([LIVE_GET_PROJECTS_STATUSES[$status]]);

    foreach ($this->created as $position => $id) {
        expect(in_array((string) $id, $ids, true))->toBe(in_array($position, $positions, true));
    }
})->with([
    'draft' => ['draft', [0, 1]],
    'open' => ['open', [2]],
    'closed' => ['closed', [3]],
]);

it('lists to a restricted sales representative only the projects of their third parties', function () {
    $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

    if (! is_string($key) || $key === '') {
        $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
    }

    $socids = array_map(trim(...), explode(',', (string) env('DOLIBARR_LIVE_RESTRICTED_SOCIDS')));
    $outside = (int) collect($this->raw->list('thirdparties', ['limit' => 50, 'properties' => 'id']))->pluck('id')->first(fn(string $id): bool => ! in_array($id, $socids, true));
    $this->raw->put("projects/{$this->created[0]}", ['socid' => (int) $socids[0]]);
    $this->raw->put("projects/{$this->created[1]}", ['socid' => $outside]);

    $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);
    $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key])->refresh();
    $this->dolibarr = new RecordingClient(app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL')));
    app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

    expect($identity->hasRight('societe.client.voir'))->toBeFalse();

    $page = $this->callTool(GetProjects::class, ['limit' => 100, 'fields' => 'id,socid'])->assertOk()->json();
    $ids = array_column($page['items'], 'id');

    expect($ids)->toContain((string) $this->created[0])
        ->and($ids)->not->toContain((string) $this->created[1])
        ->and(array_values(array_diff(array_unique(array_column($page['items'], 'socid')), $socids)))->toBe([]);
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetProjects::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])->assertOk()->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_PROJECTS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('project')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "projects by {$field}");
})->with(fn(): array => EntityDefinition::of('project')->sortFields())->with(['ASC', 'DESC']);

it('checks each private project through its detail for a caller who may not read every project', function () {
    $context = McpContext::current();
    $identity = $context->identity;
    $restricted = new DolibarrIdentity($identity->id, $identity->login, $identity->name, $identity->email, $identity->admin, array_values(array_diff($identity->rights, ['projet.all.lire'])));
    app()->instance(McpContext::class, new McpContext($context->user, $restricted, $context->client, $context->version));

    $raw = $this->raw->list('projects', ['limit' => 100, 'properties' => 'id,public']);
    $private = array_column(array_filter($raw, fn(array $project): bool => $project['public'] !== '1'), 'id');
    $page = $this->callTool(GetProjects::class, ['limit' => 100, 'fields' => 'id,ref'])->assertOk()->json();

    expect($private)->not->toBe([]);

    // The live key belongs to a user whom Dolibarr lets read every project,
    // so each private one is checked and kept.
    expect(array_column($page['items'], 'id'))->toBe(array_column($raw, 'id'))
        ->and($this->dolibarr->calls[0]['data']['properties'])->toBe('id,ref,public')
        ->and(array_slice(array_column($this->dolibarr->calls, 'path'), 1))->toBe(array_map(fn(string $id): string => "projects/{$id}", $private));

    foreach ($page['items'] as $project) {
        expect(array_keys($project))->toBe(['id', 'ref']);
    }
});

it('refuses invalid filtering, paging and sorting arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProjects::class, $arguments, $message);
})->with([
    'status as a number' => [['status' => 1], 'status'],
    'unknown status' => [['status' => 'validated'], 'The status argument must be one of: draft, open, closed.'],
    'status injection' => [['status' => 'open) or (1:=:1'], 'The status argument must be one of: draft, open, closed.'],
    'limit 0' => [['limit' => 0], 'limit'],
    'huge limit' => [['limit' => 1000], 'limit'],
    'negative page' => [['page' => -1], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'sort column' => [['sortfield' => 't.fk_statut'], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('project')->sortFields()) . '.'],
    'lowercase order' => [['sortorder' => 'asc'], 'The sortorder argument must be one of: ASC, DESC.'],
    'raw filter' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
    'third party filter' => [['thirdparty_ids' => '1'], 'Unknown argument(s): thirdparty_ids.'],
]);

it('honours the limit bounds and returns an empty page past the last one', function () {
    expect($this->callTool(GetProjects::class, ['limit' => 1, 'fields' => 'id'])->assertOk()->json()['count'])->toBe(1)
        ->and($this->callTool(GetProjects::class, ['limit' => 100, 'fields' => 'id'])->assertOk()->json()['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(100);

    $this->callTool(GetProjects::class, ['page' => 99999])->assertOk()->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('refuses the fields Dolibarr does not return, naming them after one call', function () {
    $this->callTool(GetProjects::class, ['limit' => 3, 'fields' => 'id,title,bogus,nom'])->assertHasErrors(['Unknown field(s): bogus, nom.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});
