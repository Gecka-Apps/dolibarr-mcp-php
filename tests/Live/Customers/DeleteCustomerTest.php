<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Customers\DeleteCustomer;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];
    $this->invoices = [];

    // Create a customer straight through the API, remembered for deletion
    // in case the test does not delete it.
    $this->customer = function (): int {
        $id = (int) $this->raw->post('thirdparties', ['name' => 'MCP live test customers ' . Str::random(8), 'client' => 1, 'code_client' => '-1', 'status' => 1]);
        $this->created[] = $id;

        return $id;
    };
});

afterEach(function () {
    foreach ($this->invoices ?? [] as $id) {
        $this->raw->delete("invoices/{$id}");
        fwrite(STDERR, "Live suite: created and deleted invoice {$id}\n");
    }

    foreach ($this->created ?? [] as $id) {
        try {
            $this->raw->delete("thirdparties/{$id}");
        } catch (DolibarrApiException $e) {
            expect($e->status)->toBe(404);
        }

        fwrite(STDERR, "Live suite: created and deleted third party {$id}\n");
        expect(fn() => $this->raw->get("thirdparties/{$id}"))->toThrow(DolibarrApiException::class);
    }
});

it('deletes a third party with its contacts and tells which one it was', function () {
    $id = ($this->customer)();
    $name = $this->raw->get("thirdparties/{$id}")['name'];
    $contact = (int) $this->raw->post('contacts', ['lastname' => 'MCP live test customers', 'socid' => $id]);

    $result = $this->callTool(DeleteCustomer::class, ['customer_id' => $id])->assertOk()->json();

    expect($result)->toBe(['deleted' => ['id' => (string) $id, 'name' => $name]]);

    expect(fn() => $this->raw->get("thirdparties/{$id}"))->toThrow(DolibarrApiException::class)
        ->and(fn() => $this->raw->get("contacts/{$contact}"))->toThrow(DolibarrApiException::class);

    fwrite(STDERR, "Live suite: created contact {$contact}, deleted with its third party\n");
});

it('reports a third party that no longer exists', function () {
    $id = ($this->customer)();
    $this->callTool(DeleteCustomer::class, ['customer_id' => $id])->assertOk();

    $this->callTool(DeleteCustomer::class, ['customer_id' => $id])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('keeps a third party an invoice refers to', function () {
    $id = ($this->customer)();
    $this->invoices[] = $invoice = (int) $this->raw->post('invoices', ['socid' => $id, 'type' => 0, 'date' => time()]);

    $this->callTool(DeleteCustomer::class, ['customer_id' => $id])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 409)']);

    expect($this->raw->get("thirdparties/{$id}")['id'])->toBe((string) $id)
        ->and($this->raw->get("invoices/{$invoice}")['socid'])->toBe((string) $id);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(DeleteCustomer::class, $arguments, $message);
})->with([
    'no identifier' => [[], 'customer id'],
    'zero' => [['customer_id' => 0], 'customer id'],
    'negative' => [['customer_id' => -5], 'customer id'],
    'name' => [['customer_id' => 'MCP live test'], 'customer id'],
    'list' => [['customer_id' => [1, 2]], 'customer id'],
    'unknown argument' => [['customer_id' => 1, 'cascade' => true], 'Unknown argument(s): cascade.'],
]);
