<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\DeleteOrderLine;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['commande.creer']);
    $this->order = $this->dolibarrFixture('order/detail');
    $this->dolibarr->respond('GET', 'orders/62', $this->order);
    $this->dolibarr->respond('DELETE', 'orders/62/lines/755', [...$this->order, 'total_ht' => '1065.28000000', 'lines' => [$this->order['lines'][0]]]);
});

it('reports a deletion Dolibarr answered but did not make', function () {
    $this->dolibarr->respond('DELETE', 'orders/62/lines/755', $this->order);

    DolibarrServer::tool(DeleteOrderLine::class, ['order_id' => 62, 'line_id' => 755])
        ->assertHasErrors(['Dolibarr answered that the line 755 was deleted, but the order still holds it: nothing was deleted.']);
});

it('is a deletion tool needing the order write right', function () {
    expect(app(DeleteOrderLine::class)->category())->toBe(ToolCategory::Delete)
        ->and(app(DeleteOrderLine::class)->requiredRights())->toBe(['commande.creer']);
});

it('deletes the line and echoes it with the new totals', function () {
    $result = DolibarrServer::tool(DeleteOrderLine::class, ['order_id' => 62, 'line_id' => 755])->assertOk()->json();

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE'])
        ->and($this->dolibarr->calls[1]['path'])->toBe('orders/62/lines/755')
        ->and(array_keys($result['deleted_line']))->toEqualCanonicalizing(EntityDefinition::of('order')->lineFields())
        ->and($result['deleted_line'])->toMatchArray(['id' => '755', 'description' => 'Description 3', 'date_start' => '2026-12-02T10:36:48+11:00'])
        ->and($result['order'])->toBe(['id' => '1006', 'ref' => 'REF-0002', 'status' => '0', 'total_ht' => '1065.28000000', 'total_tva' => '8356.71000000', 'total_ttc' => '655.32000000']);
});

it('refuses a line of another order, without deleting', function () {
    DolibarrServer::tool(DeleteOrderLine::class, ['order_id' => 62, 'line_id' => 18])
        ->assertHasErrors(['has no line 18.']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an order that is not a draft, without deleting', function () {
    $this->dolibarr->respond('GET', 'orders/62', [...$this->order, 'status' => '1']);

    DolibarrServer::tool(DeleteOrderLine::class, ['order_id' => 62, 'line_id' => 755])
        ->assertHasErrors(['is not a draft (status 1)']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('reports a refusal of Dolibarr', function () {
    $this->dolibarr->respond('DELETE', 'orders/62/lines/755', new DolibarrApiException('Method Not Allowed: ErrorDeleteLineNotAllowedByObjectStatus', 405));

    DolibarrServer::tool(DeleteOrderLine::class, ['order_id' => 62, 'line_id' => 755])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 405): Method Not Allowed: ErrorDeleteLineNotAllowedByObjectStatus']);
});

it('refuses identifiers that are not positive integers', function (array $arguments, string $message) {
    DolibarrServer::tool(DeleteOrderLine::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'no line' => [['order_id' => 62], 'line id'],
    'no order' => [['line_id' => 755], 'order id'],
    'negative line' => [['order_id' => 62, 'line_id' => -1], 'line id'],
]);
