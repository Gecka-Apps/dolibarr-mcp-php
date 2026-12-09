<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Tools\Categories\UnlinkCategory;
use Tests\Live\Products\DeletesLiveRecords;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, DeletesLiveRecords::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $this->cleanup = [];

    // A test product and an existing customer, each in a test category of
    // its type, which deleting the category removes. Dolibarr 24 casts a
    // type name to 0, a product category: codes only.
    $types = EntityDefinition::of('category')->types();
    $this->productId = $this->raw->post('products', ['ref' => "MCPLIVE-{$suffix}", 'label' => 'MCP live test categories', 'type' => 0]);
    $this->cleanup[] = "products/{$this->productId}";
    $this->customerId = (int) $this->raw->list('thirdparties', ['limit' => 1, 'mode' => 1, 'properties' => 'id'])[0]['id'];

    $this->productCategory = $this->raw->post('categories', ['label' => "MCP live test categories product {$suffix}", 'type' => $types['product']]);
    $this->cleanup[] = "categories/{$this->productCategory}";
    $this->customerCategory = $this->raw->post('categories', ['label' => "MCP live test categories customer {$suffix}", 'type' => $types['customer']]);
    $this->cleanup[] = "categories/{$this->customerCategory}";

    $this->raw->post("categories/{$this->productCategory}/objects/product/{$this->productId}");
    $this->raw->post("categories/{$this->customerCategory}/objects/customer/{$this->customerId}");

    // Ids of the objects of a type in a category.
    $this->members = fn(int $category, string $type): array => array_map(intval(...), (array) $this->raw->get("categories/{$category}/objects", ['type' => $type, 'onlyids' => 1]));
});

afterEach(function () {
    $this->deleteLiveRecords(array_reverse($this->cleanup ?? []));
});

it('unlinks an object from a category of its type', function (string $type) {
    [$category, $object] = $type === 'product' ? [$this->productCategory, $this->productId] : [$this->customerCategory, $this->customerId];

    expect(($this->members)($category, $type))->toBe([$object]);

    $this->callTool(UnlinkCategory::class, ['category_id' => $category, 'object_type' => $type, 'object_id' => $object])
        ->assertOk()
        ->assertSee(json_encode(['unlinked' => true, 'category_id' => $category, 'object_type' => $type, 'object_id' => $object]));

    expect(($this->members)($category, $type))->toBe([]);
})->with(['product', 'customer']);

it('succeeds on an object that is not in the category', function () {
    $arguments = ['category_id' => $this->productCategory, 'object_type' => 'product', 'object_id' => $this->productId];

    $this->callTool(UnlinkCategory::class, $arguments)->assertOk();
    $this->callTool(UnlinkCategory::class, $arguments)->assertOk();
});

it('refuses a category of another type and keeps the links', function () {
    $this->callTool(UnlinkCategory::class, ['category_id' => $this->productCategory, 'object_type' => 'customer', 'object_id' => $this->customerId])
        ->assertHasErrors(["Category {$this->productCategory} is a product category, not a customer category."]);

    expect(($this->members)($this->customerCategory, 'customer'))->toBe([$this->customerId])
        ->and(($this->members)($this->productCategory, 'product'))->toBe([$this->productId]);
});

it('reports an object that does not exist', function () {
    $this->callTool(UnlinkCategory::class, ['category_id' => $this->productCategory, 'object_type' => 'product', 'object_id' => 999999999])
        ->assertHasErrors(['No product has the id 999999999.']);
});

it('reports a category that does not exist', function () {
    $this->callTool(UnlinkCategory::class, ['category_id' => 999999999, 'object_type' => 'product', 'object_id' => $this->productId])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UnlinkCategory::class, [...['category_id' => 1, 'object_type' => 'product', 'object_id' => 1], ...$arguments], $message);
})->with([
    'unknown object type' => [['object_type' => 'warehouse'], 'The object_type argument must be one of: '],
    'zero object' => [['object_id' => 0], 'object id'],
    'missing category' => [['category_id' => null], 'category id'],
    'unknown argument' => [['all' => true], 'Unknown argument(s): all.'],
]);
