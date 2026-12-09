<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Contacts\GetContactById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['societe.contact.lire']);
});

it('returns every field of the contact but the private ones, with formatted dates', function () {
    $fixture = $this->dolibarrFixture('contact/detail');
    $this->dolibarr->respond('GET', 'contacts/1', $fixture);

    $contact = DolibarrServer::tool(GetContactById::class, ['contact_id' => 1])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'contacts/1', 'data' => []]])
        ->and(array_keys($contact))->toBe(array_values(array_diff(array_keys($fixture), ['birthday', 'phone_perso'])))
        ->and($contact['lastname'])->toBe($fixture['lastname'])
        ->and($contact['date_creation'])->toBe('2017-05-05T10:40:59+11:00');
});

it('returns the birthday and the personal phone only on request', function () {
    $this->dolibarr->respond('GET', 'contacts/1', [...$this->dolibarrFixture('contact/detail'), 'birthday' => 315493200, 'phone_perso' => '+687 99 99 99']);

    DolibarrServer::tool(GetContactById::class, ['contact_id' => 1])
        ->assertDontSee('+687 99 99 99')
        ->assertDontSee('"birthday"');

    expect(DolibarrServer::tool(GetContactById::class, ['contact_id' => 1, 'fields' => 'id,birthday,phone_perso'])->json())
        ->toBe(['id' => '1', 'phone_perso' => '+687 99 99 99', 'birthday' => '1980-01-01']);
});

it('refuses the requested fields the contact does not carry', function () {
    $this->dolibarr->respond('GET', 'contacts/1', $this->dolibarrFixture('contact/detail'));

    DolibarrServer::tool(GetContactById::class, ['contact_id' => 1, 'fields' => 'id,phone'])
        ->assertHasErrors(['Unknown field(s): phone.']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(GetContactById::class, ['contact_id' => $id])->assertHasErrors(['contact id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -1, 'jdoe@example.test']);

it('reports a contact Dolibarr does not find or does not let the user see', function (int $status, string $message) {
    $this->dolibarr->respond('GET', 'contacts/77', new DolibarrApiException($message, $status));

    DolibarrServer::tool(GetContactById::class, ['contact_id' => 77])
        ->assertHasErrors(["Dolibarr refused the request (HTTP {$status}): {$message}"]);
})->with([
    'unknown' => [404, 'Not Found: Contact not found'],
    'third party of another sales representative' => [403, 'Forbidden: Access not allowed for login jdoe'],
]);
