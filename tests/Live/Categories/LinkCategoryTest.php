<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Categories\LinkCategory;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $this->cleanup = [];

    // A test product and existing objects of the other types, each tagged
    // only with the test category of its type, which deleting the category
    // removes. Creating third parties concurrently with other suites makes
    // Dolibarr generate the same customer code twice.
    $this->objects = [];
    $this->objects['product'] = $this->raw->post('products', ['ref' => "MCPLIVE-{$suffix}", 'label' => 'MCP live test categories', 'type' => 0]);
    $this->cleanup[] = "products/{$this->objects['product']}";
    $this->objects['customer'] = (int) ($this->raw->list('thirdparties', ['limit' => 1, 'mode' => 1, 'properties' => 'id'])[0]['id'] ?? 0);
    $this->objects['supplier'] = (int) ($this->raw->list('thirdparties', ['limit' => 1, 'mode' => 4, 'properties' => 'id'])[0]['id'] ?? 0);
    $this->objects['contact'] = (int) ($this->raw->list('contacts', ['limit' => 1, 'properties' => 'id'])[0]['id'] ?? 0);
    $this->objects['actioncomm'] = (int) ($this->raw->list('agendaevents', ['limit' => 1, 'properties' => 'id'])[0]['id'] ?? 0);

    try {
        $this->objects['project'] = (int) ($this->raw->list('projects', ['limit' => 1, 'properties' => 'id'])[0]['id'] ?? 0);
    } catch (DolibarrApiException) {
        $this->objects['project'] = 0;
    }

    $this->categories = [];

    // Dolibarr 24 casts a type name to 0, a product category: codes only.
    foreach (['product', 'customer', 'supplier', 'contact', 'project', 'actioncomm'] as $type) {
        $this->categories[$type] = $this->raw->post('categories', ['label' => "MCP live test categories {$type} {$suffix}", 'type' => EntityDefinition::of('category')->types()[$type]]);
        $this->cleanup[] = "categories/{$this->categories[$type]}";
    }

    // Ids of the test objects of a type in a category. categories/object/contact/{id}
    // checks a right that does not exist, contact.lire, and refuses everyone,
    // while categories/{id}/objects knows no agenda event.
    $this->members = function (int $category, string $type): array {
        if ($type !== 'actioncomm') {
            return array_map(intval(...), (array) $this->raw->get("categories/{$category}/objects", ['type' => $type, 'onlyids' => 1]));
        }

        $categories = array_map(intval(...), array_column($this->raw->list("categories/object/actioncomm/{$this->objects['actioncomm']}"), 'id'));

        return in_array($category, $categories, true) ? [$this->objects['actioncomm']] : [];
    };
});

// Deleting a category deletes its links. Every deletion is attempted.
afterEach(function () {
    $this->deleteLiveRecords(array_reverse($this->cleanup ?? []));
});

it('links an object to a category of its type', function (string $type) {
    if ($this->objects[$type] === 0) {
        $this->markTestSkipped("The instance has no {$type} to link.");
    }

    if ($type === 'project' && ! app(App\Mcp\McpContext::class)->identity->hasRight('projet.creer')) {
        $this->callTool(LinkCategory::class, ['category_id' => $this->categories[$type], 'object_type' => $type, 'object_id' => $this->objects[$type]])
            ->assertHasErrors(['Changing the categories of a project takes the Dolibarr right projet.creer, which the user lacks.']);

        return;
    }

    $this->callTool(LinkCategory::class, ['category_id' => $this->categories[$type], 'object_type' => $type, 'object_id' => $this->objects[$type]])
        ->assertOk()
        ->assertSee(json_encode(['linked' => true, 'category_id' => $this->categories[$type], 'object_type' => $type, 'object_id' => $this->objects[$type]]));

    expect(($this->members)($this->categories[$type], $type))->toContain($this->objects[$type]);
})->with(['product', 'customer', 'supplier', 'contact', 'project', 'actioncomm']);

it('succeeds again on an object already linked', function () {
    $arguments = ['category_id' => $this->categories['product'], 'object_type' => 'product', 'object_id' => $this->objects['product']];

    $this->callTool(LinkCategory::class, $arguments)->assertOk();
    $this->callTool(LinkCategory::class, $arguments)->assertOk();

    expect(($this->members)($this->categories['product'], 'product'))->toBe([$this->objects['product']]);
});

it('refuses a category of another type, which Dolibarr would link', function (string $categoryType, string $objectType) {
    $this->callTool(LinkCategory::class, ['category_id' => $this->categories[$categoryType], 'object_type' => $objectType, 'object_id' => $this->objects[$objectType]])
        ->assertHasErrors(["Category {$this->categories[$categoryType]} is a {$categoryType} category, not a {$objectType} category."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET'])
        ->and(($this->members)($this->categories[$categoryType], $objectType))->toBe([]);
})->with([
    'product category on a customer' => ['product', 'customer'],
    'customer category on a supplier' => ['customer', 'supplier'],
    'supplier category on a customer' => ['supplier', 'customer'],
    'contact category on a product' => ['contact', 'product'],
]);

it('refuses a member link for a user without the member write right', function () {
    if (app(App\Mcp\McpContext::class)->identity->hasRight('adherent.creer')) {
        $this->markTestSkipped('The members module is enabled for this user.');
    }

    $this->assertRefusedLocally(LinkCategory::class, ['category_id' => $this->categories['product'], 'object_type' => 'member', 'object_id' => 1], 'Changing the categories of a member takes the Dolibarr right adherent.creer, which the user lacks.');
});

it('reports an object that does not exist', function () {
    $this->callTool(LinkCategory::class, ['category_id' => $this->categories['product'], 'object_type' => 'product', 'object_id' => 999999999])
        ->assertHasErrors(['No product has the id 999999999.']);
});

it('reports a category that does not exist', function () {
    $this->callTool(LinkCategory::class, ['category_id' => 999999999, 'object_type' => 'product', 'object_id' => $this->objects['product']])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(LinkCategory::class, [...['category_id' => 1, 'object_type' => 'product', 'object_id' => 1], ...$arguments], $message);
})->with([
    'object type Dolibarr links by another route' => [['object_type' => 'user'], 'The object_type argument must be one of: product, customer, supplier, contact, member, project, actioncomm.'],
    'type code' => [['object_type' => '0'], 'The object_type argument must be one of: '],
    'path in the type' => [['object_type' => 'product/1'], 'The object_type argument must be one of: '],
    'zero object' => [['object_id' => 0], 'object id'],
    'object reference' => [['object_id' => 'MCPLIVE'], 'object id'],
    'negative category' => [['category_id' => -1], 'category id'],
    'unknown argument' => [['object_ref' => 'MCPLIVE'], 'Unknown argument(s): object_ref.'],
]);
