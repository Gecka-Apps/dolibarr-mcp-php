<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\CreateCustomer;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['societe.creer']);
});

it('publishes the arguments it takes, the name required', function () {
    $schema = DolibarrServer::tools()->definition('create_customer')['inputSchema'];

    expect($schema['additionalProperties'])->toBeFalse()
        ->and($schema['required'])->toBe(['name'])
        ->and(array_keys($schema['properties']))->toBe([
            'name', 'email', 'phone', 'address', 'town', 'zip', 'name_alias', 'idprof1', 'tva_intra', 'country_id', 'type', 'status',
        ]);
});

it('creates a customer with a generated customer code', function () {
    $this->dolibarr->respond('POST', 'thirdparties', 42);

    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme', 'email' => 'contact@acme.test'])
        ->assertOk()
        ->assertSee('{"id":42}');

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'POST',
        'path' => 'thirdparties',
        'data' => [
            'name' => 'Acme',
            'email' => 'contact@acme.test',
            'client' => 1,
            'code_client' => '-1',
            'status' => 1,
        ],
    ]]);
});

it('maps the type to the customer and supplier flags', function (int $type, array $expected) {
    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme', 'type' => $type])->assertOk();

    $payload = $this->dolibarr->calls[0]['data'];

    expect(array_intersect_key($payload, array_flip(['client', 'fournisseur', 'code_client', 'code_fournisseur'])))
        ->toBe($expected);
})->with([
    'customer' => [1, ['client' => 1, 'fournisseur' => 0, 'code_client' => '-1']],
    'supplier' => [2, ['client' => 0, 'fournisseur' => 1, 'code_fournisseur' => '-1']],
    'both' => [3, ['client' => 1, 'fournisseur' => 1, 'code_client' => '-1', 'code_fournisseur' => '-1']],
]);

it('sends the optional fields as given', function () {
    DolibarrServer::tool(CreateCustomer::class, [
        'name' => 'Acme',
        'phone' => '+687 12 34 56',
        'address' => '1 rue de Sébastopol',
        'town' => 'Nouméa',
        'zip' => '98800',
        'name_alias' => 'ACME NC',
        'idprof1' => '1234567',
        'tva_intra' => 'NC123',
        'country_id' => 160,
        'status' => 0,
    ])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'phone' => '+687 12 34 56',
        'address' => '1 rue de Sébastopol',
        'town' => 'Nouméa',
        'zip' => '98800',
        'name_alias' => 'ACME NC',
        'idprof1' => '1234567',
        'tva_intra' => 'NC123',
        'country_id' => 160,
        'status' => 0,
    ]);
});

it('reads the identifier from an object answer', function () {
    $this->dolibarr->respond('POST', 'thirdparties', ['success' => ['id' => 17]]);

    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme'])->assertSee('{"id":17}');
});

it('requires a name', function () {
    DolibarrServer::tool(CreateCustomer::class, ['email' => 'contact@acme.test'])->assertHasErrors(['name']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses what Dolibarr would store wrongly or fail on', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme', ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'invalid email' => [['email' => 'not-an-email'], 'email'],
    'name longer than its column' => [['name' => str_repeat('x', 129)], 'name'],
    'VAT number longer than its column' => [['tva_intra' => str_repeat('1', 21)], 'tva intra'],
    'type outside the list' => [['type' => 4], 'The type argument must be one of: 1, 2, 3.'],
    'status outside the list' => [['status' => 5], 'The status argument must be one of: 0, 1.'],
    'country code instead of id' => [['country_id' => 'NC'], 'country id'],
    'unknown argument' => [['nom' => 'Acme'], 'Unknown argument(s): nom.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'thirdparties', new DolibarrApiException('ErrorCustomerCodeAlreadyUsed', 400));

    DolibarrServer::tool(CreateCustomer::class, ['name' => 'Acme'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 400): ErrorCustomerCodeAlreadyUsed']);
});
