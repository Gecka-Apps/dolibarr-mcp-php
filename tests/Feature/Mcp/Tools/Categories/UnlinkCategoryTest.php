<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Categories\UnlinkCategory;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->user = $this->mcpUser(['can_write' => true]);
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.contact.creer', 'societe.client.voir']);
    $this->dolibarr->respond('GET', 'categories/1', ['id' => '1', 'type' => '4', 'label' => 'SMS']);
    $this->dolibarr->respond('DELETE', 'categories/1/objects/contact/5', ['success' => ['code' => 200]]);
});

it('checks the category type, then unlinks the object', function () {
    DolibarrServer::tool(UnlinkCategory::class, ['category_id' => 1, 'object_type' => 'contact', 'object_id' => 5])
        ->assertOk()
        ->assertSee('{"unlinked":true,"category_id":1,"object_type":"contact","object_id":5}');

    expect(array_map(fn(array $call): string => "{$call['method']} {$call['path']}", $this->dolibarr->calls))
        ->toBe(['GET categories/1', 'DELETE categories/1/objects/contact/5']);
});

it('takes the write right of the module of the object, not the category right', function () {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'categorie.creer', 'categorie.supprimer', 'societe.client.voir']);

    DolibarrServer::tool(UnlinkCategory::class, ['category_id' => 1, 'object_type' => 'contact', 'object_id' => 5])
        ->assertHasErrors(['Changing the categories of a contact takes the Dolibarr right societe.contact.creer, which the user lacks.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses a category of another type than the object', function () {
    $this->dolibarr->respond('GET', 'categories/1', ['id' => '1', 'type' => '2']);

    DolibarrServer::tool(UnlinkCategory::class, ['category_id' => 1, 'object_type' => 'contact', 'object_id' => 5])
        ->assertHasErrors(['Category 1 is a customer category, not a contact category.']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('checks a restricted user may see the contact', function () {
    $this->actAsMcpUser($this->user, ['categorie.lire', 'societe.contact.creer']);
    $this->dolibarr->respond('GET', 'contacts/5', new DolibarrApiException('Not Found: Contact not found', 404));

    DolibarrServer::tool(UnlinkCategory::class, ['category_id' => 1, 'object_type' => 'contact', 'object_id' => 5])
        ->assertHasErrors(['The user cannot see contact 5 (HTTP 404).']);

    expect(array_column($this->dolibarr->calls, 'path'))->toBe(['categories/1', 'contacts/5']);
});

it('reports an object that does not exist instead of an internal error', function () {
    $this->dolibarr->respond('DELETE', 'categories/1/objects/contact/999', new DolibarrApiException('Internal Server Error: Error when fetching object', 500));

    DolibarrServer::tool(UnlinkCategory::class, ['category_id' => 1, 'object_type' => 'contact', 'object_id' => 999])
        ->assertHasErrors(['No contact has the id 999.']);
});

it('passes on any other internal error', function () {
    $this->dolibarr->respond('DELETE', 'categories/1/objects/contact/5', new DolibarrApiException('Internal Server Error: Error when unlinking object', 500));

    DolibarrServer::tool(UnlinkCategory::class, ['category_id' => 1, 'object_type' => 'contact', 'object_id' => 5])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500): Internal Server Error: Error when unlinking object']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UnlinkCategory::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'missing object type' => [['category_id' => 1, 'object_id' => 5], 'object type'],
    'missing object' => [['category_id' => 1, 'object_type' => 'contact'], 'object id'],
    'unknown object type' => [['category_id' => 1, 'object_type' => 'user', 'object_id' => 5], 'The object_type argument must be one of: '],
]);
