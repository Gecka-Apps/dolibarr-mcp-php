<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Contacts\GetContactById;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->contactId = (int) $this->raw->list('contacts', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => 'id'])[0]['id'];
});

it('returns every field of the contact but the private ones, dates formatted', function () {
    $raw = $this->raw->get("contacts/{$this->contactId}");

    $contact = $this->callTool(GetContactById::class, ['contact_id' => $this->contactId])->assertOk()->json();

    expect($raw)->toHaveKeys(['birthday', 'phone_perso'])
        ->and(array_keys($contact))->toBe(array_values(array_diff(array_keys($raw), ['birthday', 'phone_perso'])))
        ->and($contact['id'])->toBe((string) $this->contactId)
        ->and($contact['lastname'])->toBe($raw['lastname']);

    $this->assertNoRawTimestamps($contact, 'contact');
});

it('returns only the requested fields, the private ones included when named', function () {
    $contact = $this->callTool(GetContactById::class, ['contact_id' => $this->contactId, 'fields' => 'id,lastname,birthday,phone_perso,date_creation'])
        ->assertOk()
        ->json();

    expect(array_keys($contact))->toEqualCanonicalizing(['id', 'lastname', 'birthday', 'phone_perso', 'date_creation']);
    $this->assertNoRawTimestamps($contact, 'contact');
});

it('refuses the fields the contact does not carry', function () {
    $this->callTool(GetContactById::class, ['contact_id' => $this->contactId, 'fields' => 'id,phone,nom'])
        ->assertHasErrors(['Unknown field(s): phone, nom.']);
});

it('reports an unknown contact', function () {
    $this->callTool(GetContactById::class, ['contact_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetContactById::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'contact id'],
    'zero, the specimen contact in Dolibarr' => [['contact_id' => 0], 'contact id'],
    'negative' => [['contact_id' => -2], 'contact id'],
    'email' => [['contact_id' => 'jdoe@example.test'], 'contact id'],
    'fractional' => [['contact_id' => 2.5], 'contact id'],
    'unknown argument' => [['contact_id' => 1, 'includeroles' => 1], 'Unknown argument(s): includeroles.'],
]);
