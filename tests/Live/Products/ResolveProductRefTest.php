<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Products\ResolveProductRef;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->sample = $this->raw->list('products', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id,ref'])[0];
});

it('resolves an exact reference to its product, ignoring case', function (callable $variant) {
    $result = $this->callTool(ResolveProductRef::class, ['ref' => $variant($this->sample['ref'])])->assertOk()->json();

    expect($result['status'])->toBe('ok')
        ->and($result['product']['id'])->toBe($this->sample['id'])
        ->and($result['product']['ref'])->toBe($this->sample['ref']);
    $this->assertNoRawTimestamps($result['product'], 'product');
})->with([
    'as stored' => [fn(string $ref): string => $ref],
    'lower case' => [fn(string $ref): string => mb_strtolower($ref)],
    'surrounded by spaces' => [fn(string $ref): string => " {$ref} "],
]);

it('takes an underscore in the reference literally', function () {
    $withUnderscore = $this->raw->list('products', ['limit' => 1, 'properties' => 'id,ref', 'sqlfilters' => "(t.ref:like:'%\\_%')"])[0] ?? null;

    if ($withUnderscore === null) {
        $this->markTestSkipped('No product reference holds an underscore.');
    }

    $this->callTool(ResolveProductRef::class, ['ref' => $withUnderscore['ref']])->assertOk()->assertSee('"status":"ok"');
    $this->callTool(ResolveProductRef::class, ['ref' => str_replace('_', 'Z', $withUnderscore['ref'])])->assertOk()->assertSee('"status":"not_found"');
});

it('does not resolve a prefix or a pattern', function (callable $variant) {
    $this->callTool(ResolveProductRef::class, ['ref' => $variant($this->sample['ref'])])
        ->assertOk()
        ->assertSee('"status":"not_found"');
})->with([
    'prefix' => [fn(string $ref): string => mb_substr($ref, 0, -1)],
    'trailing percent sign' => [fn(string $ref): string => mb_substr($ref, 0, -1) . '%'],
    'trailing underscore' => [fn(string $ref): string => mb_substr($ref, 0, -1) . '_'],
]);

it('reports a reference no product has, whatever it holds', function (string $ref) {
    $this->callTool(ResolveProductRef::class, ['ref' => $ref])->assertOk()->assertSee('"status":"not_found"');
})->with([
    'unknown' => ['MCP-LIVE-NO-SUCH-REF'],
    'parent directory' => ['..'],
    'slash' => ['a/b'],
    'apostrophe' => ["d'x"],
    'parentheses' => ['a(b)'],
    'percent sign' => ['%'],
    'criterion injection' => ["x') or (t.rowid:>:0) or (t.ref:like:'x"],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(ResolveProductRef::class, $arguments, $message);
})->with([
    'missing' => [[], 'ref'],
    'empty' => [['ref' => ''], 'ref'],
    'too long' => [['ref' => str_repeat('x', 129)], 'ref'],
    'number' => [['ref' => 157], 'ref'],
    'unknown argument' => [['ref' => 'A', 'limit' => 2], 'Unknown argument(s): limit.'],
]);
