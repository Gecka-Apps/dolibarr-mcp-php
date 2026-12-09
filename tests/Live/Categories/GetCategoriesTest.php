<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Entities\Category;
use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Categories\GetCategories;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

/** Sortable category fields holding text. */
const LIVE_GET_CATEGORIES_TEXT_FIELDS = ['label'];

it('lists the categories of every type, type codes written as names', function () {
    $page = $this->callTool(GetCategories::class, ['limit' => 100])->assertOk()->json();
    $raw = $this->raw->list('categories', ['limit' => 100, 'properties' => 'id,type']);

    expect($page['count'])->toBe(count($raw))->toBeGreaterThan(0);

    foreach ($page['items'] as $category) {
        expect(array_keys($category))->toEqualCanonicalizing(EntityDefinition::of('category')->summary())
            ->and($category['type'])->toBeIn(array_keys(EntityDefinition::of('category')->types()));
    }
});

it('returns only the categories of the requested type, for every type the instance knows', function (string $type) {
    /** @var Category $definition */
    $definition = EntityDefinition::of('category');

    if (! array_key_exists($type, $definition->types())) {
        $this->markTestSkipped("The instance does not know the category type {$type}.");
    }

    $page = $this->callTool(GetCategories::class, ['type' => $type, 'limit' => 100])->assertOk()->json();
    $expected = array_column(array_filter(
        $this->raw->list('categories', ['limit' => 100, 'properties' => 'id,type']),
        fn(array $category): bool => (int) $category['type'] === $definition->types()[$type],
    ), 'id');

    expect(array_column($page['items'], 'id'))->toEqualCanonicalizing($expected);

    foreach ($page['items'] as $category) {
        expect($category['type'])->toBe($type);
    }
})->with([
    'product', 'supplier', 'customer', 'member', 'contact', 'bank_account', 'project', 'user', 'bank_line', 'warehouse',
    'actioncomm', 'website_page', 'ticket', 'knowledgemanagement', 'fichinter', 'order', 'invoice', 'supplier_order',
    'supplier_invoice', 'supplier_proposal', 'propal', 'project_task', 'mo',
]);

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetCategories::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 100, 'fields' => "id,{$field}"])->assertOk()->json();

    $kind = match (true) {
        in_array($field, LIVE_GET_CATEGORIES_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('category')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);

    if ($field !== 'type') {
        $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "categories by {$field}");
    }
})->with(fn(): array => EntityDefinition::of('category')->sortFields())->with(['ASC', 'DESC']);

it('keeps the requested fields, dates formatted', function () {
    $page = $this->callTool(GetCategories::class, ['fields' => 'id,label,description,date_creation,date_modification', 'limit' => 5])->assertOk()->json();

    foreach ($page['items'] as $category) {
        expect(array_keys($category))->toEqualCanonicalizing(['id', 'label', 'description', 'date_creation', 'date_modification']);
        $this->assertNoRawTimestamps($category, 'category');
    }
});

it('refuses the fields Dolibarr does not return', function () {
    $this->callTool(GetCategories::class, ['fields' => 'id,bogus'])->assertHasErrors(['Unknown field(s): bogus.']);
});

it('pages without overlap and returns an empty page past the last one', function () {
    $first = $this->callTool(GetCategories::class, ['limit' => 2, 'fields' => 'id'])->json();
    $second = $this->callTool(GetCategories::class, ['limit' => 2, 'page' => 2, 'fields' => 'id'])->json();

    expect(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')))->toBe([]);

    $this->callTool(GetCategories::class, ['page' => 99999])->assertOk()->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetCategories::class, $arguments, $message);
})->with([
    'type code 0, all types to Dolibarr' => [['type' => '0'], 'The type argument must be one of: '],
    'type code as integer' => [['type' => 2], 'type'],
    'product alias' => [['type' => 'service'], 'The type argument must be one of: '],
    'unknown type' => [['type' => 'thirdparty'], 'The type argument must be one of: '],
    'limit 0' => [['limit' => 0], 'limit'],
    'negative page' => [['page' => -1], 'page'],
    'SQL sort column' => [['sortfield' => 't.label'], 'The sortfield argument must be one of: '],
    'unknown argument' => [['sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
