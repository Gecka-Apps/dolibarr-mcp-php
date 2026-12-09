<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\Contacts\CreateContact;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->contacts = [];
    $this->thirdParties = [];

    // Create a contact through the tool, remember it for deletion and
    // return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateContact::class, $arguments)->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->contacts[] = $result['id'];

        return $this->raw->get("contacts/{$result['id']}");
    };
});

afterEach(function () {
    foreach ($this->contacts ?? [] as $id) {
        $this->raw->delete("contacts/{$id}");
        fwrite(STDERR, "Live suite: created and deleted contact {$id}\n");

        expect(fn() => $this->raw->get("contacts/{$id}"))->toThrow(DolibarrApiException::class);
    }

    foreach ($this->thirdParties ?? [] as $id) {
        $this->raw->delete("thirdparties/{$id}");
        fwrite(STDERR, "Live suite: created and deleted third party {$id}\n");
    }
});

it('creates a contact of a third party from every field', function () {
    $this->thirdParties[] = $socid = (int) $this->raw->post('thirdparties', ['name' => 'MCP live test contacts ' . Str::random(8), 'client' => 1, 'code_client' => '-1']);
    $lastname = 'MCP live test contacts ' . Str::random(8);

    $stored = ($this->create)([
        'lastname' => $lastname,
        'firstname' => 'Jane',
        'email' => 'live-contact@example.test',
        'phone_pro' => '+687 24 00 00',
        'phone_mobile' => '+687 70 00 00',
        'socid' => $socid,
    ]);

    expect($stored)->toMatchArray([
        'lastname' => $lastname,
        'firstname' => 'Jane',
        'email' => 'live-contact@example.test',
        'socid' => (string) $socid,
    ])
        ->and(str_replace([' ', '.'], '', $stored['phone_pro']))->toBe('+687240000')
        ->and(str_replace([' ', '.'], '', $stored['phone_mobile']))->toBe('+687700000');
});

it('creates a contact from a last name alone, attached to no third party', function () {
    $stored = ($this->create)(['lastname' => 'MCP live test contacts ' . Str::random(8)]);

    expect($stored['socid'])->toBeNull()
        ->and($stored['firstname'])->toBeIn(['', null]);
});

it('reports an unknown third party', function () {
    $this->callTool(CreateContact::class, ['lastname' => 'MCP live test contacts', 'socid' => 999999999])
        ->assertHasErrors([McpContext::current()->version->atLeast('23') ? 'Dolibarr refused the request (HTTP 404)' : 'Dolibarr refused the request (HTTP 500)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateContact::class, $arguments, $message);
})->with([
    'no last name' => [['firstname' => 'Jane'], 'lastname'],
    'empty last name' => [['lastname' => ''], 'lastname'],
    'blank last name' => [['lastname' => '   '], 'lastname'],
    'last name longer than the column' => [['lastname' => str_repeat('x', 51)], 'lastname'],
    'first name longer than the column' => [['lastname' => 'MCP live test', 'firstname' => str_repeat('x', 51)], 'firstname'],
    'invalid email' => [['lastname' => 'MCP live test', 'email' => 'not-an-email'], 'email'],
    'mobile longer than the column' => [['lastname' => 'MCP live test', 'phone_mobile' => str_repeat('1', 31)], 'phone mobile'],
    'third party 0' => [['lastname' => 'MCP live test', 'socid' => 0], 'socid'],
    'third party name' => [['lastname' => 'MCP live test', 'socid' => 'AMNC'], 'socid'],
    'phone field that does not exist' => [['lastname' => 'MCP live test', 'phone' => '+687 00 00 00'], 'Unknown argument(s): phone.'],
]);
