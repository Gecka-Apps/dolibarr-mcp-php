<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\CreateOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Midnight of 2026-12-02 in the zone of the fixtures, Pacific/Noumea. */
const CREATE_ORDER_DEC_2 = 1796130000;

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['commande.creer', 'societe.client.voir']);
    $this->dolibarr->respond('POST', 'orders', 64);
});

it('publishes the arguments it takes, the customer and the date required', function () {
    $schema = DolibarrServer::tools()->definition('create_order')['inputSchema'];

    expect($schema['required'])->toBe(['socid', 'date'])
        ->and(array_keys($schema['properties']))->toBe(['socid', 'date', 'delivery_date', 'ref_client', 'note_public', 'note_private']);
});

it('creates an order dated in the zone of the Dolibarr server', function () {
    DolibarrServer::tool(CreateOrder::class, ['socid' => 17, 'date' => '2026-12-02'])->assertOk()->assertSee('{"id":64}');

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'POST',
        'path' => 'orders',
        'data' => ['socid' => 17, 'date' => CREATE_ORDER_DEC_2],
    ]]);
});

it('sends the dates as midnight timestamps of the server zone and the other fields as given', function () {
    DolibarrServer::tool(CreateOrder::class, [
        'socid' => 17,
        'date' => '2026-12-02',
        'delivery_date' => '2026-12-09',
        'ref_client' => 'PO-123',
        'note_public' => 'Deliver to the back door',
        'note_private' => 'Call first',
    ])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toBe([
        'socid' => 17,
        'date' => CREATE_ORDER_DEC_2,
        'delivery_date' => CREATE_ORDER_DEC_2 + 7 * 86400,
        'ref_client' => 'PO-123',
        'note_public' => 'Deliver to the back door',
        'note_private' => 'Call first',
    ]);
});

it('checks first that a restricted user may see the customer, before Dolibarr 23.0.3 only', function (string $version, bool $checked) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['commande.creer'], new DolibarrVersion($version));
    $this->dolibarr->respond('GET', 'thirdparties/17', ['id' => '17']);

    DolibarrServer::tool(CreateOrder::class, ['socid' => 17, 'date' => '2026-12-02'])->assertOk();

    expect(array_column($this->dolibarr->calls, 'path'))->toBe($checked ? ['thirdparties/17', 'orders'] : ['orders']);
})->with([
    '22' => ['22.0.5', true],
    '23.0.2' => ['23.0.2', true],
    '23.0.3' => ['23.0.3', false],
    '24' => ['24.0.4', false],
]);

it('refuses a customer a restricted user may not see, without creating anything', function (int $status) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['commande.creer'], new DolibarrVersion('22.0.5'));
    $this->dolibarr->respond('GET', 'thirdparties/17', new DolibarrApiException('Not allowed', $status));

    DolibarrServer::tool(CreateOrder::class, ['socid' => 17, 'date' => '2026-12-02'])
        ->assertHasErrors(['Third party 17 does not exist or is not visible to you.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with([403, 404]);

it('reads the identifier from a string answer', function () {
    $this->dolibarr->respond('POST', 'orders', '65');

    DolibarrServer::tool(CreateOrder::class, ['socid' => 17, 'date' => '2026-12-02'])->assertSee('{"id":65}');
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateOrder::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no customer' => [['date' => '2026-12-02'], 'socid'],
    'no date' => [['socid' => 17], 'date'],
    'customer as a name' => [['socid' => 'ACME', 'date' => '2026-12-02'], 'socid'],
    'date in another format' => [['socid' => 17, 'date' => '02/12/2026'], 'date'],
    'impossible date' => [['socid' => 17, 'date' => '2026-02-30'], 'date'],
    'date-time' => [['socid' => 17, 'date' => '2026-12-02', 'delivery_date' => '2026-12-09T10:00:00'], 'delivery date'],
    'customer reference too long' => [['socid' => 17, 'date' => '2026-12-02', 'ref_client' => str_repeat('x', 256)], 'ref client'],
    'customer_id instead of socid' => [['customer_id' => 17, 'date' => '2026-12-02'], 'Unknown argument(s): customer_id.'],
]);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'orders', new DolibarrApiException('Not Found: Third party with id=17 not found or not allowed', 404));

    DolibarrServer::tool(CreateOrder::class, ['socid' => 17, 'date' => '2026-12-02'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Third party with id=17 not found or not allowed']);
});
