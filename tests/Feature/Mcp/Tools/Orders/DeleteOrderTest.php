<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\DeleteOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;
use Tests\Feature\Mcp\Tools\Orders\DeletingDolibarrClient;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->dolibarr = new DeletingDolibarrClient();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['commande.supprimer']);
    $this->dolibarr->respond('GET', 'orders/62', $this->dolibarrFixture('order/detail'));
    $this->dolibarr->respond('DELETE', 'orders/62', ['success' => ['code' => 200, 'message' => 'Order deleted']]);
});

it('is a deletion tool', function () {
    expect(app(DeleteOrder::class)->category())->toBe(ToolCategory::Delete);
});

it('deletes the order and tells which one it was', function () {
    $result = DolibarrServer::tool(DeleteOrder::class, ['order_id' => 62])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'orders/62', 'data' => []],
        ['method' => 'DELETE', 'path' => 'orders/62', 'data' => []],
        ['method' => 'GET', 'path' => 'orders/62', 'data' => []],
    ])
        ->and($result)->toBe(['deleted' => [
            'id' => '1006',
            'ref' => 'REF-0002',
            'status' => '0',
            'total_ht' => '5951.35000000',
            'total_tva' => '8356.71000000',
            'total_ttc' => '655.32000000',
            'socid' => '1832',
            'ref_client' => 'REF_CLIENT-0001',
        ]]);
});

it('reports a deletion Dolibarr answered but did not make', function () {
    $this->dolibarr->loseDeletions = true;

    DolibarrServer::tool(DeleteOrder::class, ['order_id' => 62])
        ->assertHasErrors(['Dolibarr answered that order 62 was deleted, but it still exists: nothing was deleted.']);
});

it('deletes nothing when the order cannot be read', function () {
    $this->dolibarr->respond('GET', 'orders/62', new DolibarrApiException('Forbidden: Access not allowed for login test', 403));

    DolibarrServer::tool(DeleteOrder::class, ['order_id' => 62])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Access not allowed for login test']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(DeleteOrder::class, ['order_id' => $id])->assertHasErrors(['order id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -62, 'REF-0002']);
