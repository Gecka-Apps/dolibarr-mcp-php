<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\SupplierOrders\GetSupplierOrderById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['fournisseur.commande.lire']);
    $this->dolibarr->respond('GET', 'supplierorders/5', $this->dolibarrFixture('supplier_order/detail'));
});

it('returns the whole supplier order with dates and reduced lines', function () {
    $order = DolibarrServer::tool(GetSupplierOrderById::class, ['order_id' => 5])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'supplierorders/5', 'data' => []]])
        ->and($order)->toMatchArray([
            'id' => '1791',
            'ref_supplier' => 'REF_SUPPLIER-0001',
            'status' => '0',
            'date' => '2026-12-02',
            'date_creation' => '2026-12-02T10:36:49+11:00',
            'delivery_date' => '2026-12-16T10:36:49+11:00',
            'date_valid' => null,
        ])
        ->and($order['lines'])->toHaveCount(2)
        ->and(array_keys($order['lines'][0]))->toEqualCanonicalizing(EntityDefinition::of('supplier_order')->lineFields())
        ->and($order['lines'][0])->toMatchArray(['id' => '661', 'fk_product' => '1', 'ref_supplier' => 'REF_SUPPLIER-0002', 'date_start' => null]);
});

it('returns only the named fields', function () {
    expect(DolibarrServer::tool(GetSupplierOrderById::class, ['order_id' => 5, 'fields' => 'id,ref,status'])->assertOk()->json())
        ->toBe(['id' => '1791', 'ref' => 'REF-0002', 'status' => '0']);
});

it('refuses a field the supplier order does not have', function () {
    DolibarrServer::tool(GetSupplierOrderById::class, ['order_id' => 5, 'fields' => 'id,supplier_name'])
        ->assertHasErrors(['Unknown field(s): supplier_name.']);
});

it('is offered to a user restricted to their own third parties, Dolibarr checking the order', function () {
    $this->actAsMcpUser($this->mcpUser(), ['fournisseur.commande.lire']);
    $this->dolibarr->respond('GET', 'supplierorders/5', new DolibarrApiException('Forbidden: Access not allowed for login test', 403));

    DolibarrServer::tool(GetSupplierOrderById::class, ['order_id' => 5])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden: Access not allowed for login test']);
});

it('refuses an identifier that is not a positive integer', function (mixed $id) {
    DolibarrServer::tool(GetSupplierOrderById::class, ['order_id' => $id])->assertHasErrors(['order id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, 'PO-1', -5]);
