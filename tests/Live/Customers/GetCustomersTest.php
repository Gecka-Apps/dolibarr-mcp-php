<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Customers\GetCustomers;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

/** Sortable customer fields holding text. */
const LIVE_CUSTOMER_TEXT_FIELDS = ['name', 'name_alias', 'code_client', 'code_fournisseur', 'email', 'phone', 'address', 'zip', 'town', 'idprof1', 'tva_intra'];

it('returns a page of customers in the summary shape', function () {
    $page = $this->callTool(GetCustomers::class)->assertOk()->json();

    expect($page)->toHaveKeys(['count', 'page', 'items'])
        ->and($page['page'])->toBe(1)
        ->and($page['count'])->toBe(count($page['items']))
        ->and($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual(20);

    foreach ($page['items'] as $customer) {
        expect(array_diff(array_keys($customer), EntityDefinition::of('customer')->summary()))->toBe([]);
        $this->assertNoRawTimestamps($customer, 'customer');
    }
});

it('sorts by every sortable field in both directions', function (string $field, string $order) {
    $page = $this->callTool(GetCustomers::class, ['sortfield' => $field, 'sortorder' => $order, 'limit' => 25, 'fields' => "id,{$field}"])
        ->assertOk()
        ->json();

    $kind = match (true) {
        in_array($field, LIVE_CUSTOMER_TEXT_FIELDS, true) => 'text',
        isset(EntityDefinition::of('customer')->dates()[$field]) => 'date',
        default => 'number',
    };

    expect($page['count'])->toBeGreaterThan(0);
    $this->assertOrdered(array_column($page['items'], $field), $order, $kind, "customers by {$field}");
})->with(fn(): array => EntityDefinition::of('customer')->sortFields())->with(['ASC', 'DESC']);

it('refuses what Dolibarr cannot sort by, listing the accepted fields', function (string $sortfield) {
    $this->assertRefusedLocally(GetCustomers::class, ['sortfield' => $sortfield], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('customer')->sortFields()) . '.');
})->with(['SQL column' => 't.nom', 'unknown field' => 'bogus', 'field without column' => 'country_code', 'injection' => 'nom;DROP TABLE llx_societe']);

it('refuses invalid paging and sorting arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetCustomers::class, $arguments, $message);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'negative limit' => [['limit' => -5], 'limit'],
    'huge limit' => [['limit' => 100000], 'limit'],
    'limit as text' => [['limit' => 'ten'], 'limit'],
    'fractional limit' => [['limit' => 1.5], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'negative page' => [['page' => -1], 'page'],
    'overflowing page' => [['page' => PHP_INT_MAX], 'page'],
    'lowercase order' => [['sortorder' => 'desc'], 'The sortorder argument must be one of: ASC, DESC.'],
    'fields as a number' => [['fields' => 12], 'fields'],
    'unknown argument' => [['search' => 'acme'], 'Unknown argument'],
]);

it('honours the limit bounds', function (int $limit) {
    $page = $this->callTool(GetCustomers::class, ['limit' => $limit, 'fields' => 'id'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual($limit);
})->with([1, 100]);

it('returns an empty page past the last one', function () {
    $this->callTool(GetCustomers::class, ['page' => 99999])
        ->assertOk()
        ->assertSee('{"count":0,"page":99999,"items":[]}');
});

it('pages without overlap', function () {
    $first = $this->callTool(GetCustomers::class, ['limit' => 5, 'fields' => 'id'])->json();
    $second = $this->callTool(GetCustomers::class, ['limit' => 5, 'page' => 2, 'fields' => 'id'])->json();

    expect(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')))->toBe([]);
});

it('keeps only the requested fields', function () {
    $page = $this->callTool(GetCustomers::class, ['limit' => 3, 'fields' => 'id,name,date_creation'])->assertOk()->json();

    foreach ($page['items'] as $customer) {
        expect(array_keys($customer))->toEqualCanonicalizing(['id', 'name', 'date_creation']);
        $this->assertNoRawTimestamps($customer, 'customer');
    }
});

it('keeps a requested field that is empty on every customer of the page', function () {
    $raw = $this->raw->list('thirdparties', ['limit' => 20, 'sortfield' => 't.rowid', 'sortorder' => 'ASC']);
    $empty = array_values(array_filter(
        array_keys($raw[0] ?? []),
        fn(string $field): bool => collect($raw)->every(fn(array $customer): bool => array_key_exists($field, $customer) && $customer[$field] === null),
    ));

    if ($empty === []) {
        $this->markTestSkipped('No property is null on every customer of the first page.');
    }

    $page = $this->callTool(GetCustomers::class, ['limit' => 20, 'fields' => 'id,' . implode(',', $empty)])->assertOk()->json();

    foreach ($page['items'] as $customer) {
        expect(array_keys($customer))->toEqualCanonicalizing(['id', ...$empty])
            ->and(array_unique(array_values(array_diff_key($customer, ['id' => true]))))->toBe([null]);
    }
});

it('refuses the fields Dolibarr does not return, naming them after one call', function () {
    $this->callTool(GetCustomers::class, ['limit' => 3, 'fields' => 'id,name,bogus,date_creation,namee'])
        ->assertHasErrors(['Unknown field(s): bogus, namee.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});
