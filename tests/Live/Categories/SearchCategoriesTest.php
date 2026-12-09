<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Categories\SearchCategories;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->suffix = bin2hex(random_bytes(4));
    $this->label = "MCP live test categories 50%_off (x) {$this->suffix}";
    $this->categories = [
        $this->raw->post('categories', ['label' => $this->label, 'type' => EntityDefinition::of('category')->types()['product']]),
        $this->raw->post('categories', ['label' => "MCP live test categories 50xxoff {$this->suffix}", 'type' => EntityDefinition::of('category')->types()['customer']]),
    ];
});

afterEach(function () {
    $this->deleteLiveRecords(array_map(fn(int $id): string => "categories/{$id}", $this->categories ?? []));
});

it('finds the categories whose label contains the text, ignoring case, in the standard tier', function () {
    $page = $this->callTool(SearchCategories::class, ['query' => strtoupper("test categories 50%_off (x) {$this->suffix}")])->assertOk()->json();

    expect($page['count'])->toBe(1)
        ->and($page['items'][0])->toMatchArray(['id' => (string) $this->categories[0], 'label' => $this->label, 'type' => 'product'])
        ->and($page['items'][0])->toHaveKeys(['description', 'color', 'position', 'date_creation']);
    $this->assertNoRawTimestamps($page['items'][0], 'category');
});

it('takes % and _ literally', function () {
    $labels = fn(string $query): array => array_column($this->callTool(SearchCategories::class, ['query' => $query])->assertOk()->json()['items'], 'label');

    expect($labels("50%_off (x) {$this->suffix}"))->toBe([$this->label])
        ->and($labels("50%_off {$this->suffix}"))->toBe([])
        ->and($labels($this->suffix))->toHaveCount(2)
        ->and($labels("50xxoff {$this->suffix}"))->toHaveCount(1);
});

it('narrows to one type', function () {
    $page = $this->callTool(SearchCategories::class, ['query' => $this->suffix, 'type' => 'customer'])->assertOk()->json();

    expect(array_column($page['items'], 'id'))->toBe([(string) $this->categories[1]])
        ->and($page['items'][0]['type'])->toBe('customer');

    $this->callTool(SearchCategories::class, ['query' => $this->suffix, 'type' => 'supplier'])->assertOk()->assertSee('"count":0');
});

it('finds nothing for filter syntax no label holds', function (string $query) {
    $this->callTool(SearchCategories::class, ['query' => $query])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
})->with([
    'criterion injection' => ["zzq') or (t.rowid:>:0) or (t.label:like:'zzq"],
    'percent signs' => ['%%zzq%%'],
    'apostrophe' => ["zz'q"],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SearchCategories::class, $arguments, $message);
})->with([
    'missing text' => [[], 'query'],
    'blank text' => [['query' => ' '], 'query'],
    'text too long' => [['query' => str_repeat('x', 181)], 'query'],
    'numeric type' => [['query' => 'x', 'type' => '0'], 'The type argument must be one of: '],
    'limit above the maximum' => [['query' => 'x', 'limit' => 101], 'limit'],
    'unknown argument' => [['query' => 'x', 'parent' => 1], 'Unknown argument(s): parent.'],
]);
