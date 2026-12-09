<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\McpContext;
use App\Mcp\Tools\Projects\SearchProjects;
use Illuminate\Support\Str;
use Tests\Live\Projects\DeletesLiveProjects;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveProjects::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();

    if (! McpContext::current()->identity->hasRight('projet.lire')) {
        $this->markTestSkipped('The projects module is disabled on this instance.');
    }

    // Three projects whose titles differ only by the characters a LIKE
    // criterion reads as wildcards or as delimiters.
    $this->tag = 'MCP live test projects ' . Str::random(6);
    $this->created = [];

    foreach (["{$this->tag} 50%_a", "{$this->tag} 50xxa", "{$this->tag} d'(x)"] as $title) {
        $this->created[] = (int) $this->raw->post('projects', ['ref' => 'auto', 'title' => $title, 'public' => 1]);
    }
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->deleteLiveProject($id);
    }
});

it('finds the projects whose title contains the text, in the standard shape', function () {
    $result = $this->callTool(SearchProjects::class, ['query' => $this->tag])->assertOk()->json();

    expect($result['count'])->toBe(3);

    foreach ($result['items'] as $project) {
        expect(array_diff(array_keys($project), EntityDefinition::of('project')->standard()))->toBe([]);
        $this->assertNoRawTimestamps($project, 'project');
    }
});

it('takes the wildcards literally', function (string $suffix, int $expected) {
    $result = $this->callTool(SearchProjects::class, ['query' => "{$this->tag} {$suffix}", 'fields' => 'id,title'])->assertOk()->json();

    expect($result['count'])->toBe($expected);
})->with([
    'percent and underscore' => ['50%_a', 1],
    'underscore alone' => ['50_', 0],
    'apostrophe and parentheses' => ["d'(x)", 1],
    'parentheses that would close the criterion' => ["d') or (t.rowid:>:0) or (t.ref:like:'", 0],
]);

it('ignores case and accents like Dolibarr', function () {
    $result = $this->callTool(SearchProjects::class, ['query' => Str::upper($this->tag) . " D'(X)", 'fields' => 'id'])->assertOk()->json();

    expect($result['count'])->toBe(1);
});

it('searches the reference too', function () {
    $ref = $this->raw->get("projects/{$this->created[0]}")['ref'];

    $result = $this->callTool(SearchProjects::class, ['query' => $ref, 'fields' => 'id,ref'])->assertOk()->json();

    expect(array_column($result['items'], 'ref'))->toContain($ref);
});

it('honours the limit and returns nothing for an unknown text', function () {
    expect($this->callTool(SearchProjects::class, ['query' => $this->tag, 'limit' => 2, 'fields' => 'id'])->json()['count'])->toBe(2);

    $this->callTool(SearchProjects::class, ['query' => 'zzz-no-such-project-' . Str::random(8)])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SearchProjects::class, $arguments, $message);
})->with([
    'no text' => [[], 'query'],
    'empty text' => [['query' => ''], 'query'],
    'blank text' => [['query' => '   '], 'query'],
    'text too long' => [['query' => str_repeat('x', 256)], 'query'],
    'text as a number' => [['query' => 12], 'query'],
    'limit 0' => [['query' => 'x', 'limit' => 0], 'limit'],
    'limit above the maximum' => [['query' => 'x', 'limit' => 101], 'limit'],
    'raw filter' => [['query' => 'x', 'sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);

it('refuses the fields Dolibarr does not return', function () {
    $this->callTool(SearchProjects::class, ['query' => $this->tag, 'fields' => 'id,bogus'])->assertHasErrors(['Unknown field(s): bogus.']);
});
