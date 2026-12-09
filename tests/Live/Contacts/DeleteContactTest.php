<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Contacts\DeleteContact;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
});

it('deletes a contact, tells which one it was, then reports it gone', function () {
    $lastname = 'MCP live test contacts ' . Str::random(8);
    $id = (int) $this->raw->post('contacts', ['lastname' => $lastname, 'firstname' => 'Ada']);

    $result = $this->callTool(DeleteContact::class, ['contact_id' => $id])->assertOk()->json();

    expect($result)->toEqual(['deleted' => ['id' => (string) $id, 'firstname' => 'Ada', 'lastname' => $lastname]]);

    fwrite(STDERR, "Live suite: created and deleted contact {$id}\n");

    expect(fn() => $this->raw->get("contacts/{$id}"))->toThrow(DolibarrApiException::class);

    $this->callTool(DeleteContact::class, ['contact_id' => $id])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteContact::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'contact id'],
    'zero' => [['contact_id' => 0], 'contact id'],
    'negative' => [['contact_id' => -1], 'contact id'],
    'name' => [['contact_id' => 'Doe'], 'contact id'],
    'unknown argument' => [['contact_id' => 1, 'socid' => 1], 'Unknown argument(s): socid.'],
]);
