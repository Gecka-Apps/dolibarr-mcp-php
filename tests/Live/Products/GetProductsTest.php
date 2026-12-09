<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Products\GetProducts;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

/** Sortable product fields holding text. */
const LIVE_GET_PRODUCTS_TEXT_FIELDS = ['ref', 'label', 'barcode'];

it('returns a page of products in the summary shape', function () {
    $page = $this->callTool(GetProducts::class)->assertOk()->json();

    expect($page['page'])->toBe(1)
        ->and($page['count'])->toBe(count($page['items']))
        ->and($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $product) {
        expect(array_diff(array_keys($product), EntityDefinition::of('product')->summary()))->toBe([])
            ->and($product)->toHaveKeys(['id', 'ref', 'label', 'type', 'status', 'status_buy']);
    }
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetProducts::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_PRODUCTS_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('product')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "products by {$field}");
})->with(fn(): array => EntityDefinition::of('product')->sortFields())->with(['ASC', 'DESC']);

it('refuses what Dolibarr cannot sort by, listing the accepted fields', function (string $sortfield) {
    $this->assertRefusedLocally(GetProducts::class, ['sortfield' => $sortfield], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('product')->sortFields()) . '.');
})->with(['SQL column' => 't.ref', 'column name' => 'tosell', 'field without column' => 'description', 'injection' => 'ref;DROP TABLE llx_product']);

it('refuses invalid paging and sorting arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetProducts::class, $arguments, $message);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'negative limit' => [['limit' => -1], 'limit'],
    'huge limit' => [['limit' => 100000], 'limit'],
    'limit as text' => [['limit' => 'ten'], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'lowercase order' => [['sortorder' => 'asc'], 'The sortorder argument must be one of: ASC, DESC.'],
    'fields as a list' => [['fields' => ['id']], 'fields'],
    'unknown argument' => [['mode' => 1], 'Unknown argument(s): mode.'],
]);

it('honours the limit bounds', function (int $limit) {
    $page = $this->callTool(GetProducts::class, ['limit' => $limit, 'fields' => 'id'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual($limit);
})->with([1, 100]);

it('returns an empty page past the last one', function () {
    $this->callTool(GetProducts::class, ['page' => 99999])->assertOk()->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('pages without overlap', function () {
    $first = $this->callTool(GetProducts::class, ['limit' => 5, 'fields' => 'id'])->json();
    $second = $this->callTool(GetProducts::class, ['limit' => 5, 'page' => 2, 'fields' => 'id'])->json();

    expect($second['count'])->toBeGreaterThan(0)
        ->and(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')))->toBe([]);
});

it('keeps only the requested fields, dates formatted', function () {
    $page = $this->callTool(GetProducts::class, ['limit' => 5, 'fields' => 'id,ref,date_creation,date_modification'])->assertOk()->json();

    foreach ($page['items'] as $product) {
        expect(array_keys($product))->toEqualCanonicalizing(['id', 'ref', 'date_creation', 'date_modification']);
        $this->assertNoRawTimestamps($product, 'product');
    }
});

it('refuses the fields Dolibarr does not return, naming them after one call', function () {
    $this->callTool(GetProducts::class, ['limit' => 3, 'fields' => 'id,bogus,ref,lable'])->assertHasErrors(['Unknown field(s): bogus, lable.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});
