<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Products\SearchProductsByRef;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('finds the products whose reference starts with the text, ignoring case, in the standard tier', function () {
    $sample = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => 'id,ref', 'sqlfilters' => "(t.ref:like:'___%')"])[0] ?? null;

    if ($sample === null) {
        $this->markTestSkipped('No product reference of three characters or more.');
    }

    $prefix = mb_strtolower(mb_substr($sample['ref'], 0, 3));
    $page = $this->callTool(SearchProductsByRef::class, ['ref_prefix' => $prefix, 'limit' => 100])->assertOk()->json();

    expect(array_column($page['items'], 'id'))->toContain($sample['id']);

    foreach ($page['items'] as $product) {
        expect(mb_strtolower($product['ref']))->toStartWith($prefix)
            ->and(array_keys($product))->toEqualCanonicalizing(array_values(array_intersect(EntityDefinition::of('product')->standard(), array_keys($product))));
        $this->assertNoRawTimestamps($product, 'product');
    }
});

it('takes an underscore literally', function () {
    $withUnderscore = $this->raw->list('products', ['limit' => 1, 'properties' => 'id,ref', 'sqlfilters' => "(t.ref:like:'%\\_%')"])[0] ?? null;

    if ($withUnderscore === null) {
        $this->markTestSkipped('No product reference holds an underscore.');
    }

    $prefix = mb_substr($withUnderscore['ref'], 0, mb_strpos($withUnderscore['ref'], '_') + 1);
    $page = $this->callTool(SearchProductsByRef::class, ['ref_prefix' => $prefix, 'limit' => 100])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0);

    foreach ($page['items'] as $product) {
        expect(mb_strtolower($product['ref']))->toStartWith(mb_strtolower($prefix));
    }
});

it('finds nothing for wildcards and filter syntax that no reference starts with', function (string $text) {
    $this->callTool(SearchProductsByRef::class, ['ref_prefix' => $text])->assertOk()->assertSee('{"count":0,"page":1,"items":[]}');
})->with([
    'percent sign' => ['%'],
    'underscore' => ['_'],
    'backslash' => ['\\'],
    'criterion injection' => ["zzq') or (t.rowid:>:0) or (t.ref:like:'zzq"],
    'apostrophe and parentheses' => ["zz'q(x)"],
    'double quote, which Dolibarr refuses in a query' => ['zz"q'],
    'substitution keyword' => ['__NOW__'],
    'colon' => ['zz:q:1'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SearchProductsByRef::class, $arguments, $message);
})->with([
    'missing' => [[], 'ref prefix'],
    'empty' => [['ref_prefix' => ''], 'ref prefix'],
    'blank' => [['ref_prefix' => '   '], 'ref prefix'],
    'too long' => [['ref_prefix' => str_repeat('x', 129)], 'ref prefix'],
    'number' => [['ref_prefix' => 10], 'ref prefix'],
    'limit 0' => [['ref_prefix' => 'A', 'limit' => 0], 'limit'],
    'unknown sort field' => [['ref_prefix' => 'A', 'sortfield' => 't.ref'], 'The sortfield argument must be one of: '],
    'unknown argument' => [['ref_prefix' => 'A', 'mode' => 1], 'Unknown argument(s): mode.'],
]);

it('keeps the requested fields and refuses those Dolibarr does not return', function () {
    $ref = $this->raw->list('products', ['limit' => 1, 'properties' => 'ref'])[0]['ref'];

    $page = $this->callTool(SearchProductsByRef::class, ['ref_prefix' => $ref, 'fields' => 'id,ref,date_creation'])->assertOk()->json();

    expect(array_keys($page['items'][0]))->toEqualCanonicalizing(['id', 'ref', 'date_creation']);

    $this->callTool(SearchProductsByRef::class, ['ref_prefix' => $ref, 'fields' => 'id,ref,bogus'])->assertHasErrors(['Unknown field(s): bogus.']);
});
