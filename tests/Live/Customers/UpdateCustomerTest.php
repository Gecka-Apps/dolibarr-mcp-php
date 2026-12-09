<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Customers\UpdateCustomer;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];

    // Create a third party straight through the API, remember it for
    // deletion and return its id.
    $this->thirdParty = function (int $client, int $supplier): int {
        $payload = ['name' => 'MCP live test customers ' . Str::random(8), 'client' => $client, 'fournisseur' => $supplier, 'status' => 1];
        $payload += $client > 0 ? ['code_client' => '-1'] : [];
        $payload += $supplier > 0 ? ['code_fournisseur' => '-1'] : [];

        $id = (int) $this->raw->post('thirdparties', $payload);
        $this->created[] = $id;

        return $id;
    };
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->raw->delete("thirdparties/{$id}");
        fwrite(STDERR, "Live suite: created and deleted third party {$id}\n");

        expect(fn() => $this->raw->get("thirdparties/{$id}"))->toThrow(DolibarrApiException::class);
    }
});

it('changes the given fields only and returns the stored third party in the standard shape', function () {
    $id = ($this->thirdParty)(1, 0);
    $before = $this->raw->get("thirdparties/{$id}");
    $name = 'MCP live test customers ' . Str::random(8);

    $customer = $this->callTool(UpdateCustomer::class, [
        'customer_id' => $id,
        'name' => $name,
        'email' => 'live-update@example.test',
        'phone' => '+687 11 22 33',
        'address' => '2 updated street',
        'town' => 'Updated town',
        'zip' => '98801',
        'name_alias' => 'Updated alias',
        'idprof1' => '7654321',
        'tva_intra' => 'NC999',
        'status' => 0,
    ])->assertOk()->json();

    $stored = $this->raw->get("thirdparties/{$id}");

    expect(array_diff(array_keys($customer), EntityDefinition::of('customer')->standard()))->toBe([])
        ->and($customer['name'])->toBe($name)
        ->and($stored)->toMatchArray([
            'name' => $name,
            'email' => 'live-update@example.test',
            'phone' => '+687112233',
            'address' => '2 updated street',
            'town' => 'Updated town',
            'zip' => '98801',
            'name_alias' => 'Updated alias',
            'idprof1' => '7654321',
            'tva_intra' => 'NC999',
            'status' => '0',
            'client' => '1',
            'fournisseur' => '0',
            'code_client' => $before['code_client'],
        ]);

    $this->assertNoRawTimestamps($customer, 'customer');
});

it('changes the country through its id', function () {
    $id = ($this->thirdParty)(1, 0);
    $country = (int) $this->raw->get('thirdparties/' . (int) $this->raw->list('thirdparties', ['limit' => 1, 'sqlfilters' => '(t.fk_pays:>:0)', 'properties' => 'id'])[0]['id'])['country_id'];

    $this->callTool(UpdateCustomer::class, ['customer_id' => $id, 'country_id' => $country])->assertOk();

    expect((int) $this->raw->get("thirdparties/{$id}")['country_id'])->toBe($country);
});

it('turns a customer into a supplier as well, generating the supplier code and keeping the customer flag', function () {
    $id = ($this->thirdParty)(1, 0);
    $before = $this->raw->get("thirdparties/{$id}");

    $this->callTool(UpdateCustomer::class, ['customer_id' => $id, 'fournisseur' => 1])->assertOk();
    $stored = $this->raw->get("thirdparties/{$id}");

    expect($stored['client'])->toBe('1')
        ->and($stored['fournisseur'])->toBe('1')
        ->and($stored['code_client'])->toBe($before['code_client'])
        ->and($stored['code_fournisseur'])->toBeString()->not->toBe('')->not->toBe('-1');
});

it('turns a supplier into a customer, generating the customer code and keeping the supplier code', function (int $client) {
    $id = ($this->thirdParty)(0, 1);
    $before = $this->raw->get("thirdparties/{$id}");

    $this->callTool(UpdateCustomer::class, ['customer_id' => $id, 'client' => $client])->assertOk();
    $stored = $this->raw->get("thirdparties/{$id}");

    expect($stored['client'])->toBe((string) $client)
        ->and($stored['fournisseur'])->toBe('1')
        ->and($stored['code_fournisseur'])->toBe($before['code_fournisseur'])
        ->and($stored['code_client'])->toBeString()->not->toBe('')->not->toBe('-1');
})->with(['customer' => 1, 'prospect' => 2, 'customer and prospect' => 3]);

it('turns the flags off one at a time', function () {
    $id = ($this->thirdParty)(1, 1);

    $this->callTool(UpdateCustomer::class, ['customer_id' => $id, 'client' => 0])->assertOk();
    $stored = $this->raw->get("thirdparties/{$id}");

    expect($stored['client'])->toBe('0')->and($stored['fournisseur'])->toBe('1');

    $this->callTool(UpdateCustomer::class, ['customer_id' => $id, 'fournisseur' => 0])->assertOk();

    expect($this->raw->get("thirdparties/{$id}")['fournisseur'])->toBe('0');
});

it('reports an unknown third party', function () {
    $this->callTool(UpdateCustomer::class, ['customer_id' => 999999999, 'name' => 'MCP live test'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('reports an unknown third party when a flag is turned on', function () {
    $this->callTool(UpdateCustomer::class, ['customer_id' => 999999999, 'client' => 1])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);

    expect($this->dolibarr->calls)->toHaveCount(1);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateCustomer::class, $arguments, $message);
})->with([
    'no identifier' => [['name' => 'MCP live test'], 'customer id'],
    'identifier 0' => [['customer_id' => 0, 'name' => 'MCP live test'], 'customer id'],
    'nothing to change' => [['customer_id' => 1], 'Nothing to change: give at least one of name, email, phone, address, town, zip, name_alias, idprof1, tva_intra, country_id, status, client, fournisseur.'],
    'empty name' => [['customer_id' => 1, 'name' => ''], 'name'],
    'blank name' => [['customer_id' => 1, 'name' => '   '], 'The name cannot be blank.'],
    'name longer than the column' => [['customer_id' => 1, 'name' => str_repeat('x', 129)], 'name'],
    'invalid email' => [['customer_id' => 1, 'email' => 'not-an-email'], 'email'],
    'phone longer than the column' => [['customer_id' => 1, 'phone' => str_repeat('1', 31)], 'phone'],
    'country code instead of id' => [['customer_id' => 1, 'country_id' => 'NC'], 'country id'],
    'client outside the list' => [['customer_id' => 1, 'client' => 4], 'The client argument must be one of: 0, 1, 2, 3.'],
    'client as text' => [['customer_id' => 1, 'client' => 'yes'], 'client'],
    'fournisseur outside the list' => [['customer_id' => 1, 'fournisseur' => 3], 'The fournisseur argument must be one of: 0, 1.'],
    'status outside the list' => [['customer_id' => 1, 'status' => 9], 'The status argument must be one of: 0, 1.'],
    'creation type' => [['customer_id' => 1, 'type' => 3], 'Unknown argument(s): type.'],
    'customer code' => [['customer_id' => 1, 'code_client' => 'X'], 'Unknown argument(s): code_client.'],
]);
