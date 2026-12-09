<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Categories\LinkCategory;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Category type code of each object type the link tools take. */
const LINK_CATEGORY_TYPE_CODES = ['product' => '0', 'supplier' => '1', 'customer' => '2', 'member' => '3', 'contact' => '4', 'project' => '6', 'actioncomm' => '10'];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->user = $this->mcpUser(['can_write' => true]);
    $this->actAsMcpUser($this->user, ['categorie.lire', 'produit.creer', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'categories/4', ['id' => '4', 'type' => '0', 'label' => 'Web']);
    $this->dolibarr->respond('POST', 'categories/4/objects/product/18', ['success' => ['code' => 200]]);
});

it('publishes the object types the API links', function () {
    $schema = DolibarrServer::tools()->definition('link_category')['inputSchema'];

    expect($schema['required'])->toBe(['category_id', 'object_type', 'object_id'])
        ->and($schema['properties']['object_type']['enum'])->toBe(['product', 'customer', 'supplier', 'contact', 'member', 'project', 'actioncomm']);
});

it('checks the category type, then links the object', function () {
    DolibarrServer::tool(LinkCategory::class, ['category_id' => 4, 'object_type' => 'product', 'object_id' => 18])
        ->assertOk()
        ->assertSee('{"linked":true,"category_id":4,"object_type":"product","object_id":18}');

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET categories/4', 'POST categories/4/objects/product/18']);
});

it('links a product with the service write right alone', function () {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'service.creer', 'societe.client.voir']);

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 4, 'object_type' => 'product', 'object_id' => 18])->assertOk();
});

it('takes the write right of the module of the object, which the user may lack', function (string $type, array $rights, string $needed) {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.client.voir', ...$rights]);

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 4, 'object_type' => $type, 'object_id' => 18])
        ->assertHasErrors(["Changing the categories of a {$type} takes the Dolibarr right {$needed}, which the user lacks."]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'product' => ['product', ['categorie.creer'], 'produit.creer or service.creer'],
    'customer' => ['customer', ['societe.lire'], 'societe.creer'],
    'supplier' => ['supplier', ['produit.creer'], 'societe.creer'],
    'contact' => ['contact', ['societe.creer'], 'societe.contact.creer'],
    'member' => ['member', [], 'adherent.creer'],
    'project' => ['project', ['projet.lire'], 'projet.creer'],
    'event with the read right only' => ['actioncomm', ['agenda.allactions.read'], 'agenda.allactions.read and agenda.allactions.create'],
]);

it('refuses a category of another type than the object', function (string $type, string $code, string $name) {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.creer', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'categories/4', ['id' => '4', 'type' => $code]);

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 4, 'object_type' => $type, 'object_id' => 2])
        ->assertHasErrors(["Category 4 is a {$name} category, not a {$type} category."]);

    expect($this->dolibarr->calls)->toHaveCount(1);
})->with([
    'product category on a customer' => ['customer', '0', 'product'],
    'customer category on a supplier' => ['supplier', '2', 'customer'],
    'supplier category on a customer' => ['customer', '1', 'supplier'],
]);

it('links each object type through its own path', function (string $type) {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.client.voir', 'produit.creer', 'societe.creer', 'societe.contact.creer', 'adherent.creer', 'projet.creer', 'agenda.allactions.read', 'agenda.allactions.create']);
    $this->dolibarr->respond('GET', 'categories/7', ['id' => '7', 'type' => LINK_CATEGORY_TYPE_CODES[$type]]);

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 7, 'object_type' => $type, 'object_id' => 3])->assertOk();

    expect(end($this->dolibarr->calls))->toBe(['method' => 'POST', 'path' => "categories/7/objects/{$type}/3", 'data' => []]);
})->with(array_keys(LINK_CATEGORY_TYPE_CODES));

it('checks a restricted user may see the object, which Dolibarr does not', function (string $type, string $lookup) {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.creer', 'societe.contact.creer', 'projet.creer']);
    $this->dolibarr->respond('GET', 'categories/7', ['id' => '7', 'type' => LINK_CATEGORY_TYPE_CODES[$type]]);
    $this->dolibarr->respond('GET', "{$lookup}/3", new DolibarrApiException('Access not allowed for login test', 403));

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 7, 'object_type' => $type, 'object_id' => 3])
        ->assertHasErrors(["The user cannot see {$type} 3 (HTTP 403)."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'GET']);
})->with([
    'customer' => ['customer', 'thirdparties'],
    'supplier' => ['supplier', 'thirdparties'],
    'contact' => ['contact', 'contacts'],
    'project' => ['project', 'projects'],
]);

it('links the object a restricted user can see', function () {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.creer']);
    $this->dolibarr->respond('GET', 'categories/7', ['id' => '7', 'type' => '2']);
    $this->dolibarr->respond('GET', 'thirdparties/3', ['id' => '3']);

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 7, 'object_type' => 'customer', 'object_id' => 3])->assertOk();

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET categories/7', 'GET thirdparties/3', 'POST categories/7/objects/customer/3']);
});

it('reports an object that does not exist instead of an internal error', function () {
    $this->dolibarr->respond('POST', 'categories/4/objects/product/999', new DolibarrApiException('Internal Server Error: Error when fetching object', 500));

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 4, 'object_type' => 'product', 'object_id' => 999])
        ->assertHasErrors(['No product has the id 999.']);
});

it('reports a category that does not exist', function () {
    $this->dolibarr->respond('GET', 'categories/999', new DolibarrApiException('Not Found: category not found', 404));

    DolibarrServer::tool(LinkCategory::class, ['category_id' => 999, 'object_type' => 'product', 'object_id' => 18])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: category not found']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(LinkCategory::class, [...['category_id' => 4, 'object_type' => 'product', 'object_id' => 18], ...$arguments])
        ->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'unknown object type' => [['object_type' => 'invoice'], 'The object_type argument must be one of: product, customer, supplier, contact, member, project, actioncomm.'],
    'type code' => [['object_type' => '0'], 'The object_type argument must be one of: '],
    'zero object' => [['object_id' => 0], 'object id'],
    'object reference' => [['object_id' => 'ABOSMS'], 'object id'],
    'zero category' => [['category_id' => 0], 'category id'],
    'unknown argument' => [['object_ref' => 'X'], 'Unknown argument(s): object_ref.'],
]);
