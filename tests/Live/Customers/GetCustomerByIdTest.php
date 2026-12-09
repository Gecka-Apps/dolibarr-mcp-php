<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Tools\Customers\GetCustomerById;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->customerId = (int) $this->raw->list('thirdparties', ['limit' => 1, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => 'id'])[0]['id'];
});

it('returns every field of the third party but the web service key, dates formatted', function () {
    $raw = $this->raw->get("thirdparties/{$this->customerId}");

    $customer = $this->callTool(GetCustomerById::class, ['customer_id' => $this->customerId])->assertOk()->json();

    expect($raw)->toHaveKey('webservices_key')
        ->and(array_keys($customer))->toBe(array_values(array_diff(array_keys($raw), ['webservices_key'])))
        ->and($customer['id'])->toBe((string) $this->customerId)
        ->and($customer['name'])->toBe($raw['name']);

    $this->assertNoRawTimestamps($customer, 'customer');
    $this->assertConfiguredZoneMatches($raw, ['birth']);
});

it('returns only the requested fields, the web service key included when named', function () {
    $customer = $this->callTool(GetCustomerById::class, ['customer_id' => $this->customerId, 'fields' => 'id,name,webservices_key,date_creation'])
        ->assertOk()
        ->json();

    expect(array_keys($customer))->toEqualCanonicalizing(['id', 'name', 'webservices_key', 'date_creation']);
    $this->assertNoRawTimestamps($customer, 'customer');
});

it('refuses the fields the third party does not carry', function () {
    $this->callTool(GetCustomerById::class, ['customer_id' => $this->customerId, 'fields' => 'id,nom,siren'])
        ->assertHasErrors(['Unknown field(s): nom, siren.']);
});

it('reports an unknown third party', function () {
    $this->callTool(GetCustomerById::class, ['customer_id' => 999999999])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetCustomerById::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'customer id'],
    'zero' => [['customer_id' => 0], 'customer id'],
    'negative' => [['customer_id' => -1], 'customer id'],
    'name' => [['customer_id' => 'AMNC'], 'customer id'],
    'fractional' => [['customer_id' => 1.5], 'customer id'],
    'fields as a list' => [['customer_id' => 1, 'fields' => ['id']], 'fields'],
    'unknown argument' => [['customer_id' => 1, 'id' => 1], 'Unknown argument(s): id.'],
]);
