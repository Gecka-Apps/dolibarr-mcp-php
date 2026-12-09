<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\SupplierOrders\GetSupplierOrders;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['fournisseur.commande.lire', 'societe.client.voir']);
});

it('lists supplier orders with the summary properties and dates', function () {
    $this->dolibarr->respond('GET', 'supplierorders', $this->dolibarrFixture('supplier_order/list'));

    $page = DolibarrServer::tool(GetSupplierOrders::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'supplierorders',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,ref,ref_supplier,socid,date_creation,date_commande,delivery_date,total_ht,total_ttc,status,billed',
        ],
    ]])
        ->and($page['count'])->toBe(2)
        ->and($page['items'][1])->toMatchArray([
            'id' => '1791',
            'ref_supplier' => 'REF_SUPPLIER-0001',
            'status' => '0',
            'date_creation' => '2026-12-02T10:36:49+11:00',
            'date_commande' => null,
            'delivery_date' => '2026-12-16T10:36:49+11:00',
        ]);
});

it('passes every status to the status parameter of the endpoint', function (string $status) {
    DolibarrServer::tool(GetSupplierOrders::class, ['status' => $status, 'page' => 2])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['status' => $status, 'page' => 1])->not->toHaveKey('sqlfilters');
})->with(['draft', 'validated', 'approved', 'running', 'received_start', 'received_end', 'cancelled', 'refused']);

it('refuses a status the endpoint would ignore', function (mixed $status) {
    DolibarrServer::tool(GetSupplierOrders::class, ['status' => $status])
        ->assertHasErrors(['The status argument must be one of: draft, validated, approved, running, received_start, received_end, cancelled, refused.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([1, '1', 'Draft', 'received']);

it('filters on the supplier through a criterion, never thirdparty_ids', function () {
    DolibarrServer::tool(GetSupplierOrders::class, ['socid' => 23])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => '(t.fk_soc:=:23)'])->not->toHaveKey('thirdparty_ids');
});

it('is not offered to a user restricted to their own third parties up to 24.0.3', function (string $version) {
    $this->actAsMcpUser($this->mcpUser(), ['fournisseur.commande.lire'], new DolibarrVersion($version));

    DolibarrServer::tool(GetSupplierOrders::class)->assertNotRegistered();

    expect($this->dolibarr->calls)->toBe([]);
})->with(['22.0.5', '23.0.4', '24.0.3']);

it('is offered to a restricted user from 24.0.4, which restricts the list itself', function () {
    $this->actAsMcpUser($this->mcpUser(), ['fournisseur.commande.lire'], new DolibarrVersion('24.0.4'));

    DolibarrServer::tool(GetSupplierOrders::class, ['socid' => 23])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => '(t.fk_soc:=:23)'])->not->toHaveKey('thirdparty_ids');
});

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetSupplierOrders::class, ['sortfield' => $field])->assertOk();

    expect($this->dolibarr->calls[0]['data']['sortfield'])->toBe($column);
})->with([
    'delivery date' => ['delivery_date', 't.date_livraison'],
    'order date' => ['date_commande', 't.date_commande'],
    'supplier reference' => ['ref_supplier', 't.ref_supplier'],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetSupplierOrders::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'computed date field' => [['sortfield' => 'date'], 'The sortfield argument must be one of:'],
    'supplier as a name' => [['socid' => 'OPT'], 'socid'],
    'thirdparty_ids itself' => [['thirdparty_ids' => '1,2'], 'Unknown argument(s): thirdparty_ids.'],
    'limit 0' => [['limit' => 0], 'limit'],
]);

it('returns an empty page when Dolibarr finds no supplier order', function () {
    $this->dolibarr->respond('GET', 'supplierorders', []);

    DolibarrServer::tool(GetSupplierOrders::class, ['status' => 'refused'])->assertSee('{"count":0,"page":1,"items":[]}');
});

it('keeps the other Dolibarr failures as errors', function () {
    $this->dolibarr->respond('GET', 'supplierorders', new DolibarrApiException('Forbidden', 403));

    DolibarrServer::tool(GetSupplierOrders::class)->assertHasErrors(['Dolibarr refused the request (HTTP 403): Forbidden']);
});
