<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Contacts\DeleteContact;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['societe.contact.supprimer']);
    $this->dolibarr->respond('GET', 'contacts/31', $this->dolibarrFixture('contact/detail'));
});

it('deletes the contact and tells which one it was', function () {
    $this->dolibarr->respond('DELETE', 'contacts/31', ['success' => ['code' => 200, 'message' => 'Contact deleted']]);

    DolibarrServer::tool(DeleteContact::class, ['contact_id' => 31])
        ->assertOk()
        ->assertSee('{"deleted":{"id":"1","lastname":"Lastname 1","firstname":""}}');

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'contacts/31', 'data' => []],
        ['method' => 'DELETE', 'path' => 'contacts/31', 'data' => []],
    ]);
});

it('deletes nothing when the contact cannot be read', function () {
    $this->dolibarr->respond('GET', 'contacts/31', new DolibarrApiException('Not Found: Contact not found', 404));

    DolibarrServer::tool(DeleteContact::class, ['contact_id' => 31])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Contact not found']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(DeleteContact::class, ['contact_id' => $id])->assertHasErrors(['contact id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -31, 'Doe']);
