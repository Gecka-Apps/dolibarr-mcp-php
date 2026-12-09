<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Contacts\UpdateContact;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.contact.creer']);
    $this->dolibarr->respond('PUT', 'contacts/1', $this->dolibarrFixture('contact/detail'));
});

it('sends only the given fields and returns the stored contact in the standard shape', function () {
    $contact = DolibarrServer::tool(UpdateContact::class, ['contact_id' => 1, 'phone_mobile' => '+687 70 00 00'])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'PUT',
        'path' => 'contacts/1',
        'data' => ['phone_mobile' => '+687 70 00 00'],
    ]])
        ->and(array_keys($contact))->each->toBeIn(EntityDefinition::of('contact')->standard())
        ->and($contact)->not->toHaveKeys(['birthday', 'phone_perso', 'note_private']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateContact::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no identifier' => [['lastname' => 'Doe'], 'contact id'],
    'nothing to change' => [['contact_id' => 1], 'Nothing to change: give at least one of lastname, firstname, email, phone_pro, phone_mobile.'],
    'blank last name' => [['contact_id' => 1, 'lastname' => ' '], 'The last name cannot be blank.'],
    'empty last name' => [['contact_id' => 1, 'lastname' => ''], 'lastname'],
    'invalid email' => [['contact_id' => 1, 'email' => 'jane@'], 'email'],
    'phone longer than its column' => [['contact_id' => 1, 'phone_pro' => str_repeat('1', 31)], 'phone pro'],
    'move to another third party' => [['contact_id' => 1, 'socid' => 2], 'Unknown argument(s): socid.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('PUT', 'contacts/1', new DolibarrApiException('Not Found: Contact not found', 404));

    DolibarrServer::tool(UpdateContact::class, ['contact_id' => 1, 'firstname' => 'Jane'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Contact not found']);
});
