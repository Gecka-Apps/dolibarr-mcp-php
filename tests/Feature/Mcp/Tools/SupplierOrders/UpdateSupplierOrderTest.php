<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\SupplierOrders\UpdateSupplierOrder;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Midnight of 2026-12-16 in the zone of the fixtures, Pacific/Noumea. */
const UPDATE_SUPPLIER_ORDER_DEC_16 = 1797339600;

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['fournisseur.commande.creer']);
    $this->order = $this->dolibarrFixture('supplier_order/detail');
    $this->dolibarr->respond('GET', 'supplierorders/5', $this->order);
    $this->dolibarr->respond('PUT', 'supplierorders/5', $this->order);
});

it('sends only the changed fields and returns the updated header', function () {
    $result = DolibarrServer::tool(UpdateSupplierOrder::class, [
        'order_id' => 5,
        'ref_supplier' => 'Q-2026-119',
        'delivery_date' => '2026-12-16',
        'note_public' => 'New public note',
        'note_private' => 'New private note',
    ])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([
        ['method' => 'GET', 'path' => 'supplierorders/5', 'data' => []],
        ['method' => 'PUT', 'path' => 'supplierorders/5', 'data' => [
            'ref_supplier' => 'Q-2026-119',
            'note_public' => 'New public note',
            'note_private' => 'New private note',
            'delivery_date' => UPDATE_SUPPLIER_ORDER_DEC_16,
        ]],
    ])
        ->and(array_keys($result))->toEqualCanonicalizing([
            'id', 'ref', 'ref_supplier', 'socid', 'status', 'date_creation', 'delivery_date',
            'total_ht', 'total_tva', 'total_ttc', 'note_public', 'note_private',
        ])
        ->and($result['delivery_date'])->toBe('2026-12-16T10:36:49+11:00');
});

it('refuses an order that is no longer a draft, without writing', function (string $status) {
    $this->dolibarr->respond('GET', 'supplierorders/5', [...$this->order, 'status' => $status]);

    DolibarrServer::tool(UpdateSupplierOrder::class, ['order_id' => 5, 'note_public' => 'Late'])
        ->assertHasErrors(["Supplier order REF-0002 is not a draft (status {$status})"]);

    expect(array_column($this->dolibarr->calls, 'method'))->toBe(['GET']);
})->with(['1', '2', '3', '5', '6', '9']);

it('reports an order Dolibarr did not update', function () {
    $this->dolibarr->respond('PUT', 'supplierorders/5', false);

    DolibarrServer::tool(UpdateSupplierOrder::class, ['order_id' => 5, 'note_public' => 'x'])
        ->assertHasErrors(['Dolibarr did not update the supplier order 5.']);
});

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(UpdateSupplierOrder::class, ['order_id' => 5, ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'nothing to change' => [[], 'Nothing to change'],
    'order date' => [['date' => '2026-12-02'], 'Unknown argument(s): date.'],
    'supplier change' => [['socid' => 3], 'Unknown argument(s): socid.'],
    'delivery date-time' => [['delivery_date' => '2026-12-16 10:00'], 'delivery date'],
]);
