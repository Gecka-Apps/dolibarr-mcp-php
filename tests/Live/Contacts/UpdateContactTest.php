<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Contacts\UpdateContact;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->contactId = (int) $this->raw->post('contacts', [
        'lastname' => 'MCP live test contacts ' . Str::random(8),
        'firstname' => 'Before',
        'email' => 'before@example.test',
        'phone_mobile' => '+687700000',
    ]);
});

afterEach(function () {
    if (isset($this->contactId)) {
        $this->raw->delete("contacts/{$this->contactId}");
        fwrite(STDERR, "Live suite: created and deleted contact {$this->contactId}\n");

        expect(fn() => $this->raw->get("contacts/{$this->contactId}"))->toThrow(DolibarrApiException::class);
    }
});

it('changes the given fields only and returns the stored contact in the standard shape', function () {
    $lastname = 'MCP live test contacts ' . Str::random(8);

    $contact = $this->callTool(UpdateContact::class, [
        'contact_id' => $this->contactId,
        'lastname' => $lastname,
        'email' => 'after@example.test',
        'phone_pro' => '+687 24 11 11',
    ])->assertOk()->json();

    $stored = $this->raw->get("contacts/{$this->contactId}");

    expect(array_diff(array_keys($contact), EntityDefinition::of('contact')->standard()))->toBe([])
        ->and($contact['lastname'])->toBe($lastname)
        ->and($stored)->toMatchArray([
            'lastname' => $lastname,
            'firstname' => 'Before',
            'email' => 'after@example.test',
        ])
        ->and(str_replace([' ', '.'], '', $stored['phone_pro']))->toBe('+687241111')
        ->and(str_replace([' ', '.'], '', $stored['phone_mobile']))->toBe('+687700000');

    $this->assertNoRawTimestamps($contact, 'contact');
});

it('reports an unknown contact', function () {
    $this->callTool(UpdateContact::class, ['contact_id' => 999999999, 'firstname' => 'Nobody'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateContact::class, $arguments, $message);
})->with([
    'no identifier' => [['lastname' => 'MCP live test'], 'contact id'],
    'identifier 0' => [['contact_id' => 0, 'lastname' => 'MCP live test'], 'contact id'],
    'nothing to change' => [['contact_id' => 1], 'Nothing to change: give at least one of lastname, firstname, email, phone_pro, phone_mobile.'],
    'empty last name' => [['contact_id' => 1, 'lastname' => ''], 'lastname'],
    'blank last name' => [['contact_id' => 1, 'lastname' => "\t "], 'The last name cannot be blank.'],
    'last name longer than the column' => [['contact_id' => 1, 'lastname' => str_repeat('x', 51)], 'lastname'],
    'invalid email' => [['contact_id' => 1, 'email' => 'nope@'], 'email'],
    'phone as a number' => [['contact_id' => 1, 'phone_pro' => 687240000], 'phone pro'],
    'move to another third party' => [['contact_id' => 1, 'socid' => 2], 'Unknown argument(s): socid.'],
    'phone field that does not exist' => [['contact_id' => 1, 'phone' => '1'], 'Unknown argument(s): phone.'],
]);
