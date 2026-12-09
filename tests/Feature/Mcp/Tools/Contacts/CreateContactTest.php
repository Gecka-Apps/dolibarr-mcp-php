<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Contacts\CreateContact;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.contact.creer']);
    $this->dolibarr->respond('POST', 'contacts', 31);
});

it('publishes the arguments it takes, the last name required', function () {
    $schema = DolibarrServer::tools()->definition('create_contact')['inputSchema'];

    expect($schema['required'])->toBe(['lastname'])
        ->and(array_keys($schema['properties']))->toBe(['lastname', 'firstname', 'email', 'phone_pro', 'phone_mobile', 'socid']);
});

it('creates a contact from the given fields', function () {
    DolibarrServer::tool(CreateContact::class, [
        'lastname' => 'Doe',
        'firstname' => 'Jane',
        'email' => 'jane@acme.test',
        'phone_pro' => '+687 24 00 00',
        'phone_mobile' => '+687 70 00 00',
        'socid' => 12,
    ])
        ->assertOk()
        ->assertSee('{"id":31}');

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'POST',
        'path' => 'contacts',
        'data' => [
            'lastname' => 'Doe',
            'firstname' => 'Jane',
            'email' => 'jane@acme.test',
            'phone_pro' => '+687 24 00 00',
            'phone_mobile' => '+687 70 00 00',
            'socid' => 12,
        ],
    ]]);
});

it('creates a contact from a last name alone', function () {
    DolibarrServer::tool(CreateContact::class, ['lastname' => 'Accounting department'])->assertOk()->assertSee('{"id":31}');

    expect($this->dolibarr->calls[0]['data'])->toBe(['lastname' => 'Accounting department']);
});

it('reads the third party first for a restricted user on Dolibarr 22 only', function (string $version, array $rights, bool $reads) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.contact.creer', ...$rights], new DolibarrVersion($version));
    $this->dolibarr->respond('GET', 'thirdparties/12', ['id' => '12']);

    DolibarrServer::tool(CreateContact::class, ['lastname' => 'Doe', 'socid' => 12])->assertOk();

    expect(array_column($this->dolibarr->calls, 'method'))->toBe($reads ? ['GET', 'POST'] : ['POST']);
})->with([
    'restricted on 22' => ['22.0.5', [], true],
    'restricted on 23' => ['23.0.3', [], false],
    'seeing every third party on 22' => ['22.0.5', ['societe.client.voir'], false],
]);

it('creates nothing when Dolibarr 22 does not let a restricted user see the third party', function () {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.contact.creer'], new DolibarrVersion('22.0.5'));
    $this->dolibarr->respond('GET', 'thirdparties/12', new DolibarrApiException('Forbidden: Access not allowed for login jdoe on this thirdparty', 403));

    DolibarrServer::tool(CreateContact::class, ['lastname' => 'Doe', 'socid' => 12])
        ->assertHasErrors(['Third party 12 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateContact::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no last name' => [['firstname' => 'Jane'], 'lastname'],
    'blank last name' => [['lastname' => '  '], 'lastname'],
    'last name longer than its column' => [['lastname' => str_repeat('x', 51)], 'lastname'],
    'invalid email' => [['lastname' => 'Doe', 'email' => 'jane'], 'email'],
    'third party 0' => [['lastname' => 'Doe', 'socid' => 0], 'socid'],
    'phone field that does not exist' => [['lastname' => 'Doe', 'phone' => '+687 24 00 00'], 'Unknown argument(s): phone.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'contacts', new DolibarrApiException('Not Found: Thirdparty with id=999 not found or not allowed', 404));

    DolibarrServer::tool(CreateContact::class, ['lastname' => 'Doe', 'socid' => 999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Thirdparty with id=999 not found or not allowed']);
});
