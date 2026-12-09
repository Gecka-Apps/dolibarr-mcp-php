<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Customers\CreateCustomer;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];

    // Create a third party through the tool, remember it for deletion and
    // return it as Dolibarr stored it.
    $this->create = function (array $arguments): array {
        $result = $this->callTool(CreateCustomer::class, $arguments)->assertOk()->json();

        expect($result['id'])->toBeInt();
        $this->created[] = $result['id'];

        return $this->raw->get("thirdparties/{$result['id']}");
    };
});

// Every third party a test creates is deleted, and the deletion checked.
afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->raw->delete("thirdparties/{$id}");
        fwrite(STDERR, "Live suite: created and deleted third party {$id}\n");

        expect(fn() => $this->raw->get("thirdparties/{$id}"))->toThrow(DolibarrApiException::class);
    }
});

it('creates a customer with a generated customer code', function () {
    $name = 'MCP live test ' . Str::random(8);

    $stored = ($this->create)([
        'name' => $name,
        'email' => 'live-test@example.test',
        'phone' => '+687 00 00 00',
        'address' => '1 test street',
        'zip' => '98800',
        'town' => 'Test town',
        'name_alias' => 'Live alias',
    ]);

    // Dolibarr strips the spaces of a phone number.
    expect($stored)->toMatchArray([
        'name' => $name,
        'email' => 'live-test@example.test',
        'phone' => '+687000000',
        'address' => '1 test street',
        'zip' => '98800',
        'town' => 'Test town',
        'name_alias' => 'Live alias',
        'client' => '1',
        'fournisseur' => '0',
        'status' => '1',
    ])
        ->and($stored['code_client'])->toBeString()->not->toBe('-1')->not->toBe('');
});

it('maps the type to the customer and supplier flags', function (int $type, string $client, string $supplier) {
    $stored = ($this->create)(['name' => 'MCP live test ' . Str::random(8), 'type' => $type, 'status' => 0]);

    expect($stored['client'])->toBe($client)
        ->and($stored['fournisseur'])->toBe($supplier)
        ->and($stored['status'])->toBe('0');

    if ($supplier === '1') {
        expect($stored['code_fournisseur'])->toBeString()->not->toBe('-1')->not->toBe('');
    }
})->with([
    'customer' => [1, '1', '0'],
    'supplier' => [2, '0', '1'],
    'both' => [3, '1', '1'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateCustomer::class, $arguments, $message);
})->with([
    'no name' => [['email' => 'live-test@example.test'], 'name'],
    'empty name' => [['name' => ''], 'name'],
    'blank name' => [['name' => '   '], 'name'],
    'name longer than the column' => [['name' => str_repeat('x', 129)], 'name'],
    'invalid email' => [['name' => 'MCP live test', 'email' => 'not-an-email'], 'email'],
    'town longer than the column' => [['name' => 'MCP live test', 'town' => str_repeat('x', 51)], 'town'],
    'type outside the list' => [['name' => 'MCP live test', 'type' => 4], 'The type argument must be one of: 1, 2, 3.'],
    'status outside the list' => [['name' => 'MCP live test', 'status' => 5], 'The status argument must be one of: 0, 1.'],
    'country code instead of id' => [['name' => 'MCP live test', 'country_id' => 'NC'], 'country id'],
    'unknown argument' => [['name' => 'MCP live test', 'nom' => 'MCP live test'], 'Unknown argument(s): nom.'],
]);
