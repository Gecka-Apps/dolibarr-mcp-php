<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\SupplierOrders\DeleteSupplierOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;
use Tests\Feature\Mcp\Tools\Orders\DeletingDolibarrClient;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->dolibarr = new DeletingDolibarrClient();
    $this->actAsMcpUser($this->mcpUser(['can_delete' => true]), ['fournisseur.commande.supprimer']);
    $this->dolibarr->respond('GET', 'supplierorders/5', $this->dolibarrFixture('supplier_order/detail'));
    $this->dolibarr->respond('DELETE', 'supplierorders/5', ['success' => ['code' => 200, 'message' => 'Supplier order deleted']]);
});

it('is a deletion tool', function () {
    expect(app(DeleteSupplierOrder::class)->category())->toBe(ToolCategory::Delete);
});

it('deletes the supplier order and tells which one it was', function () {
    $result = DolibarrServer::tool(DeleteSupplierOrder::class, ['order_id' => 5])->assertOk()->json();

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET', 'DELETE', 'GET'])
        ->and($this->dolibarr->calls[1]['path'])->toBe('supplierorders/5')
        ->and($result['deleted'])->toMatchArray(['id' => '1791', 'ref' => 'REF-0002', 'ref_supplier' => 'REF_SUPPLIER-0001', 'socid' => '1833', 'status' => '0']);
});

it('reports a deletion Dolibarr answered but did not make', function () {
    $this->dolibarr->loseDeletions = true;

    DolibarrServer::tool(DeleteSupplierOrder::class, ['order_id' => 5])
        ->assertHasErrors(['Dolibarr answered that supplier order 5 was deleted, but it still exists: nothing was deleted.']);
});

it('deletes nothing when the order cannot be read', function () {
    $this->dolibarr->respond('GET', 'supplierorders/5', new DolibarrApiException('Not Found: Supplier order not found', 404));

    DolibarrServer::tool(DeleteSupplierOrder::class, ['order_id' => 5])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: Supplier order not found']);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(DeleteSupplierOrder::class, ['order_id' => $id])->assertHasErrors(['order id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, 'PO-5']);
