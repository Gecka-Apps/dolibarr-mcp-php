<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\CreateOrder;
use App\Mcp\Tools\Orders\DeleteOrder;
use App\Mcp\Tools\Orders\GetOrderById;
use App\Mcp\Tools\Orders\GetOrders;
use App\Mcp\Tools\Orders\UpdateOrder;
use App\Mcp\Tools\SupplierOrders\CreateSupplierOrder;
use App\Mcp\Tools\SupplierOrders\GetSupplierOrderById;
use App\Mcp\Tools\SupplierOrders\GetSupplierOrders;
use Tests\Live\Orders\SeedsOrders;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class, SeedsOrders::class);

// The order tools as a user restricted to the third parties they are sales
// representative of. The administrator seeds an order and a supplier order
// for one of those third parties ("own") and for a new third party the user
// is not linked to ("foreign").
beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->seeding(function () {
        $this->foreign = $this->seedThirdParty();
        $this->foreignOrder = $this->seedOrder($this->foreign, ['ref_client' => 'MCP-FOREIGN']);
        $this->foreignSupplierOrder = $this->seedSupplierOrder($this->foreign, ['ref_supplier' => 'MCP-FOREIGN']);
    });

    $this->own = $this->connectAsRestrictedUser()[0];

    $this->seeding(function () {
        $this->ownOrder = $this->seedOrder($this->own, ['ref_client' => 'MCP-OWN']);
        $this->ownSupplierOrder = $this->seedSupplierOrder($this->own, ['ref_supplier' => 'MCP-OWN']);
    });
});

afterEach(function () {
    $this->deleteSeeds();
});

it('lists no order of a foreign customer, where thirdparty_ids would list them up to 24.0.3', function () {
    $page = $this->callTool(GetOrders::class, ['socid' => $this->foreign, 'fields' => 'id'])->assertOk()->json();
    $leak = array_map(intval(...), array_column($this->restrictedRaw->list('orders', ['thirdparty_ids' => (string) $this->foreign, 'properties' => 'id']), 'id'));

    expect($page['count'])->toBe(0)
        ->and($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => "(t.fk_soc:=:{$this->foreign})"])->not->toHaveKey('thirdparty_ids');

    if (app(DolibarrVersion::class)->atLeast('24.0.4')) {
        expect($leak)->not->toContain($this->foreignOrder);
    } else {
        expect($leak)->toContain($this->foreignOrder);
    }
});

it('lists the orders of an own customer, and only own orders without a filter', function () {
    $own = $this->callTool(GetOrders::class, ['socid' => $this->own,'limit' => 100, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id'])->assertOk()->json();
    $all = $this->callTool(GetOrders::class, ['limit' => 100, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id,socid'])->assertOk()->json();

    expect(array_map(intval(...), array_column($own['items'], 'id')))->toContain($this->ownOrder)
        ->and(array_map(intval(...), array_column($all['items'], 'id')))->toContain($this->ownOrder)->not->toContain($this->foreignOrder);
});

it('cannot read, change or delete a foreign order', function () {
    $this->callTool(GetOrderById::class, ['order_id' => $this->foreignOrder])->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);
    $this->callTool(UpdateOrder::class, ['order_id' => $this->foreignOrder, 'note_public' => 'x'])->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);
    $this->callTool(DeleteOrder::class, ['order_id' => $this->foreignOrder])->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);

    expect($this->raw->get("orders/{$this->foreignOrder}")['ref_client'])->toBe('MCP-FOREIGN');
});

it('reads an own order', function () {
    expect($this->callTool(GetOrderById::class, ['order_id' => $this->ownOrder, 'fields' => 'id,ref_client'])->assertOk()->json())
        ->toBe(['id' => (string) $this->ownOrder, 'ref_client' => 'MCP-OWN']);
});

it('creates an order for an own customer and refuses a foreign one', function () {
    $created = $this->callTool(CreateOrder::class, ['socid' => $this->own, 'date' => '2026-11-15'])->assertOk()->json();
    $this->track('orders', $created['id']);

    // From 23.0.3 Dolibarr refuses the customer itself, before that the tool does.
    $checked = app(DolibarrVersion::class)->atLeast('23.0.3');

    $this->callTool(CreateOrder::class, ['socid' => $this->foreign, 'date' => '2026-11-15'])
        ->assertHasErrors([$checked ? "with id={$this->foreign} not found or not allowed" : "Third party {$this->foreign} does not exist or is not visible to you."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe([$checked ? 'POST' : 'GET'])
        ->and($this->raw->list('orders', ['thirdparty_ids' => (string) $this->foreign, 'properties' => 'id']))->toHaveCount(1);
});

it('is offered the supplier order list only where Dolibarr restricts it', function () {
    $leak = array_map(intval(...), array_column($this->restrictedRaw->list('supplierorders', ['limit' => 100, 'sortfield' => 't.rowid', 'sortorder' => 'DESC', 'properties' => 'id']), 'id'));

    if (! app(DolibarrVersion::class)->atLeast('24.0.4')) {
        expect($leak)->toContain($this->foreignSupplierOrder)
            ->and(DolibarrServer::tools()->names())->not->toContain('get_supplier_orders');

        $this->callTool(GetSupplierOrders::class)->assertNotRegistered();

        return;
    }

    $page = $this->callTool(GetSupplierOrders::class, ['limit' => 100, 'sortfield' => 'id', 'sortorder' => 'DESC', 'fields' => 'id'])->assertOk()->json();
    $own = $this->callTool(GetSupplierOrders::class, ['socid' => $this->own, 'limit' => 100, 'fields' => 'id'])->assertOk()->json();
    $foreign = $this->callTool(GetSupplierOrders::class, ['socid' => $this->foreign, 'fields' => 'id'])->assertOk()->json();

    expect($leak)->not->toContain($this->foreignSupplierOrder)
        ->and(array_map(intval(...), array_column($page['items'], 'id')))->toContain($this->ownSupplierOrder)->not->toContain($this->foreignSupplierOrder)
        ->and(array_map(intval(...), array_column($own['items'], 'id')))->toContain($this->ownSupplierOrder)
        ->and($foreign['count'])->toBe(0);
});

it('reads an own supplier order and cannot read a foreign one', function () {
    expect($this->callTool(GetSupplierOrderById::class, ['order_id' => $this->ownSupplierOrder, 'fields' => 'id,ref_supplier'])->assertOk()->json())
        ->toBe(['id' => (string) $this->ownSupplierOrder, 'ref_supplier' => 'MCP-OWN']);

    $this->callTool(GetSupplierOrderById::class, ['order_id' => $this->foreignSupplierOrder])->assertHasErrors(['Dolibarr refused the request (HTTP 403)']);
});

it('creates a supplier order for an own supplier and refuses a foreign one', function () {
    $created = $this->callTool(CreateSupplierOrder::class, ['socid' => $this->own])->assertOk()->json();
    $this->track('supplierorders', $created['id']);

    $this->callTool(CreateSupplierOrder::class, ['socid' => $this->foreign])
        ->assertHasErrors(["Third party {$this->foreign} does not exist or is not visible to you."]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});
