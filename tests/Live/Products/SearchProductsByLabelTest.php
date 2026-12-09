<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\SearchProductsByLabel;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];
});

afterEach(function () {
    $this->deleteLiveRecords(array_map(fn(int $id): string => "products/{$id}", $this->created ?? []));
});

it('finds the products whose label contains the text, ignoring case', function () {
    $sample = $this->raw->list('products', ['limit' => 1, 'properties' => 'id,label', 'sqlfilters' => "(t.label:like:'_____%')"])[0];
    $word = mb_strtoupper(mb_substr($sample['label'], 1, 3));

    $page = $this->callTool(SearchProductsByLabel::class, ['query' => $word, 'limit' => 100])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0);

    foreach ($page['items'] as $product) {
        expect(mb_strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $product['label'])))->toContain(mb_strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $word)));
        $this->assertNoRawTimestamps($product, 'product');
    }
});

it('matches %, _ and backslash literally, and an apostrophe or parentheses as any character', function () {
    $suffix = bin2hex(random_bytes(4));
    $label = "MCP live test products 100%_off d'x (a\\b) {$suffix}";
    $this->created[] = $this->raw->post('products', ['ref' => "MCPLIVE-LBL-{$suffix}", 'label' => $label, 'type' => 0]);
    $this->created[] = $this->raw->post('products', ['ref' => "MCPLIVE-LBL2-{$suffix}", 'label' => "MCP live test products 100xxoff {$suffix}", 'type' => 0]);

    $found = fn(string $text): array => array_column($this->callTool(SearchProductsByLabel::class, ['query' => $text])->assertOk()->json()['items'], 'label');

    expect($found("100%_off d'x (a\\b) {$suffix}"))->toBe([$label])
        ->and($found("100%_off {$suffix}"))->toBe([])
        ->and($found('100%_off'))->toContain($label)->not->toContain("MCP live test products 100xxoff {$suffix}")
        ->and($found("(a\\b) {$suffix}"))->toBe([$label])
        ->and($found("d_x _a\\b_ {$suffix}"))->toBe([]);
});

it('finds nothing for filter syntax and wildcards no label holds', function (string $text) {
    $this->callTool(SearchProductsByLabel::class, ['query' => $text])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
})->with([
    'criterion injection' => ["zzq') or (t.rowid:>:0) or (t.label:like:'zzq"],
    'percent signs' => ['%%%zzq'],
    'underscores' => ['zzq___'],
    'substitution keyword' => ['__USER_ID__'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SearchProductsByLabel::class, $arguments, $message);
})->with([
    'missing' => [[], 'query'],
    'blank' => [['query' => ' '], 'query'],
    'too long' => [['query' => str_repeat('x', 256)], 'query'],
    'list' => [['query' => ['a']], 'query'],
    'page 0' => [['query' => 'a', 'page' => 0], 'page'],
    'unknown argument' => [['query' => 'a', 'description' => 'b'], 'Unknown argument(s): description.'],
    'label_search instead of query' => [['label_search' => 'a'], 'Unknown argument(s): label_search.'],
]);
