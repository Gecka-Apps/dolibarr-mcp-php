<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Customers\SearchCustomers;
use App\Mcp\Tools\Customers\SearchSuppliers;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];
    $this->tag = Str::lower(Str::random(6));

    // Create a third party straight through the API and remember it for
    // deletion.
    $this->thirdParty = function (string $name, int $client, int $supplier): int {
        $payload = ['name' => $name, 'client' => $client, 'fournisseur' => $supplier, 'status' => 1];
        $payload += $client > 0 ? ['code_client' => '-1'] : [];
        $payload += $supplier > 0 ? ['code_fournisseur' => '-1'] : [];

        $id = (int) $this->raw->post('thirdparties', $payload);
        $this->created[] = $id;

        return $id;
    };
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->raw->delete("thirdparties/{$id}");
        fwrite(STDERR, "Live suite: created and deleted third party {$id}\n");

        expect(fn() => $this->raw->get("thirdparties/{$id}"))->toThrow(DolibarrApiException::class);
    }
});

it('finds customers by name and by alias, in the standard shape, prospects included and suppliers left out', function () {
    $named = ($this->thirdParty)("MCP live test customers {$this->tag} named", 1, 0);
    $aliased = ($this->thirdParty)('MCP live test customers alias holder', 3, 0);
    $this->raw->put("thirdparties/{$aliased}", ['name_alias' => "Alias {$this->tag}"]);
    $prospect = ($this->thirdParty)("MCP live test customers {$this->tag} prospect", 2, 0);
    $supplier = ($this->thirdParty)("MCP live test customers {$this->tag} supplier", 0, 1);

    $page = $this->callTool(SearchCustomers::class, ['query' => strtoupper($this->tag)])->assertOk()->json();
    $ids = array_map(intval(...), array_column($page['items'], 'id'));

    expect($ids)->toEqualCanonicalizing([$named, $aliased, $prospect])
        ->and($ids)->not->toContain($supplier);

    foreach ($page['items'] as $customer) {
        expect(array_diff(array_keys($customer), EntityDefinition::of('customer')->standard()))->toBe([])
            ->and($customer['client'])->toBeIn(['1', '2', '3']);
        $this->assertNoRawTimestamps($customer, 'customer');
    }
});

it('finds suppliers only through the supplier search', function () {
    $supplier = ($this->thirdParty)("MCP live test customers {$this->tag} supplier", 0, 1);
    $both = ($this->thirdParty)("MCP live test customers {$this->tag} both", 1, 1);
    ($this->thirdParty)("MCP live test customers {$this->tag} customer", 1, 0);

    $page = $this->callTool(SearchSuppliers::class, ['query' => $this->tag])->assertOk()->json();

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toEqualCanonicalizing([$supplier, $both])
        ->and(array_unique(array_column($page['items'], 'fournisseur')))->toBe(['1']);
});

it('matches wildcards, backslashes and filter syntax literally', function (string $query, bool $found) {
    $id = ($this->thirdParty)("MCP live test {$this->tag} 100%_x\\y (a'b) fin", 1, 0);
    ($this->thirdParty)("MCP live test {$this->tag} 1000 axy ab fin", 1, 0);

    $page = $this->callTool(SearchCustomers::class, ['query' => str_replace('TAG', $this->tag, $query), 'fields' => 'id,name'])->assertOk()->json();

    expect(array_map(intval(...), array_column($page['items'], 'id')))->toBe($found ? [$id] : []);
})->with([
    'percent and underscore' => ['TAG 100%_x', true],
    'backslash' => ['%_x\\y', true],
    'apostrophe and parentheses' => ["(a'b) fin", true],
    'percent alone' => ['TAG 10%', false],
    'underscore alone' => ['TAG 1000_', false],
    'percent as a wildcard' => ['TAG 1%0 axy', false],
    'criterion injection' => ["TAG') or (t.rowid:>:0) or (t.nom:like:'", false],
    'substitution variable' => ['TAG __NOW__', false],
]);

it('returns only third parties whose name or alias contains the query', function () {
    $page = $this->callTool(SearchCustomers::class, ['query' => 'a', 'limit' => 100, 'fields' => 'id,name,name_alias,client'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0);

    foreach ($page['items'] as $customer) {
        $text = Str::lower(Str::ascii(($customer['name'] ?? '') . ' ' . ($customer['name_alias'] ?? '')));

        expect($text)->toContain('a')
            ->and($customer['client'])->toBeIn(['1', '2', '3']);
    }
});

it('returns an empty page when nothing matches', function (string $tool) {
    $this->callTool($tool, ['query' => "no such third party {$this->tag}"])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
})->with([SearchCustomers::class, SearchSuppliers::class]);

it('pages without overlap and sorts', function (string $field, string $order) {
    $first = $this->callTool(SearchCustomers::class, ['query' => 'e', 'limit' => 5, 'sortfield' => $field, 'sortorder' => $order, 'fields' => "id,{$field}"])->assertOk()->json();
    $second = $this->callTool(SearchCustomers::class, ['query' => 'e', 'limit' => 5, 'page' => 2, 'sortfield' => $field, 'sortorder' => $order, 'fields' => "id,{$field}"])->assertOk()->json();

    expect($first['count'])->toBe(5)
        ->and(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')))->toBe([]);

    $this->assertOrdered(array_column($first['items'], $field), $order, $field === 'name' ? 'text' : ($field === 'id' ? 'number' : 'date'), "search by {$field}");
})->with(['id', 'name', 'date_creation'])->with(['ASC', 'DESC']);

it('honours the limit bounds', function (int $limit) {
    $page = $this->callTool(SearchCustomers::class, ['query' => 'a', 'limit' => $limit, 'fields' => 'id'])->assertOk()->json();

    expect($page['count'])->toBeGreaterThan(0)->toBeLessThanOrEqual($limit);
})->with([1, 100]);

it('keeps the web service key out unless requested, and refuses unknown fields after one call', function () {
    $page = $this->callTool(SearchCustomers::class, ['query' => 'a', 'limit' => 3])->assertOk()->json();

    foreach ($page['items'] as $customer) {
        expect($customer)->not->toHaveKey('webservices_key');
    }

    $this->callTool(SearchCustomers::class, ['query' => 'a', 'limit' => 3, 'fields' => 'id,webservices_key,bogus'])
        ->assertHasErrors(['Unknown field(s): bogus.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(SearchCustomers::class, $arguments, $message);
})->with([
    'no query' => [[], 'query'],
    'empty query' => [['query' => ''], 'query'],
    'blank query' => [['query' => "  \t "], 'query'],
    'query longer than a name' => [['query' => str_repeat('a', 129)], 'query'],
    'query as a list' => [['query' => ['a']], 'query'],
    'limit 0' => [['query' => 'a', 'limit' => 0], 'limit'],
    'huge limit' => [['query' => 'a', 'limit' => 1000], 'limit'],
    'page 0' => [['query' => 'a', 'page' => 0], 'page'],
    'overflowing page' => [['query' => 'a', 'page' => PHP_INT_MAX], 'page'],
    'sort column' => [['query' => 'a', 'sortfield' => 't.nom'], 'The sortfield argument must be one of:'],
    'lowercase order' => [['query' => 'a', 'sortorder' => 'asc'], 'The sortorder argument must be one of: ASC, DESC.'],
    'raw filter' => [['query' => 'a', 'sqlfilters' => '(t.rowid:>:0)'], 'Unknown argument(s): sqlfilters.'],
]);
