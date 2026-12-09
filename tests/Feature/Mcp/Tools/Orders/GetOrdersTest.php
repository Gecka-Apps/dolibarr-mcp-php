<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Orders\GetOrders;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['commande.lire', 'societe.client.voir']);
});

it('lists orders with the summary properties and calendar dates, without the payment link', function () {
    $this->dolibarr->respond('GET', 'orders', $this->dolibarrFixture('order/list'));

    $page = DolibarrServer::tool(GetOrders::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'orders',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,ref,ref_client,socid,date,delivery_date,total_ht,total_ttc,status,billed',
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['items'][0])->toBe([
            'id' => '1007',
            'ref' => 'REF-0001',
            'status' => '-1',
            'total_ht' => '4971.43000000',
            'total_ttc' => '4971.43000000',
            'socid' => '1832',
            'ref_client' => null,
            'billed' => '0',
            'date' => '2026-12-02',
            'delivery_date' => null,
        ]);
});

it('filters on a status through a criterion on its code', function (string $status, int $code) {
    DolibarrServer::tool(GetOrders::class, ['status' => $status, 'page' => 3, 'limit' => 50])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 50,
        'page' => 2,
        'sqlfilters' => "(t.fk_statut:=:{$code})",
    ])->not->toHaveKey('status');
})->with([
    'draft' => ['draft', 0],
    'validated' => ['validated', 1],
    'in process' => ['in_process', 2],
    'closed' => ['closed', 3],
    'cancelled' => ['cancelled', -1],
]);

it('filters on the customer through a criterion for a user who sees every third party', function () {
    DolibarrServer::tool(GetOrders::class, ['socid' => 17, 'status' => 'validated'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])
        ->toMatchArray(['sqlfilters' => '(t.fk_statut:=:1) and (t.fk_soc:=:17)'])
        ->not->toHaveKey('thirdparty_ids');
});

it('filters on the customer through a criterion for a user restricted to their own third parties', function () {
    $this->actAsMcpUser($this->mcpUser(), ['commande.lire']);

    DolibarrServer::tool(GetOrders::class, ['socid' => 17, 'status' => 'cancelled'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])
        ->toMatchArray(['sqlfilters' => '(t.fk_statut:=:-1) and (t.fk_soc:=:17)'])
        ->not->toHaveKey('thirdparty_ids');
});

it('sends no filter when none is given', function () {
    DolibarrServer::tool(GetOrders::class)->assertOk();

    expect($this->dolibarr->calls[0]['data'])->not->toHaveKeys(['sqlfilters', 'thirdparty_ids', 'status']);
});

it('refuses any other status, listing the accepted ones', function (mixed $status) {
    DolibarrServer::tool(GetOrders::class, ['status' => $status])
        ->assertHasErrors(['The status argument must be one of: draft, validated, in_process, closed, cancelled.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['bogus', 'Draft', '1', 'delivered']);

it('refuses a customer that is not a positive integer', function (mixed $customer) {
    DolibarrServer::tool(GetOrders::class, ['socid' => $customer])->assertHasErrors(['socid']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -3, 'ACME', '1) or (1:=:1']);

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetOrders::class, ['sortfield' => $field, 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sortfield' => $column, 'sortorder' => 'DESC']);
})->with([
    'date' => ['date', 't.date_commande'],
    'delivery date' => ['delivery_date', 't.date_livraison'],
    'billed' => ['billed', 't.facture'],
    'status' => ['status', 't.fk_statut'],
]);

it('refuses the SQL column of a field', function () {
    DolibarrServer::tool(GetOrders::class, ['sortfield' => 't.date_commande'])->assertHasErrors(['The sortfield argument must be one of: id, ref,']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('asks Dolibarr for the lines when they are requested and reduces them', function () {
    $this->dolibarr->respond('GET', 'orders', $this->dolibarrFixture('order/list-with-lines'));

    $page = DolibarrServer::tool(GetOrders::class, ['fields' => 'id,ref,total_ttc,lines'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,ref,total_ttc,lines')
        ->and(array_keys($page['items'][1]))->toBe(['id', 'ref', 'total_ttc', 'lines'])
        ->and($page['items'][1]['lines'])->toHaveCount(2)
        ->and(array_keys($page['items'][1]['lines'][0]))->toEqualCanonicalizing(EntityDefinition::of('order')->lineFields())
        ->and($page['items'][1]['lines'][1]['date_start'])->toBe('2026-12-02T10:36:48+11:00');
});

it('returns the payment link only when it is named', function () {
    $this->dolibarr->respond('GET', 'orders', [['id' => '1', 'online_payment_url' => 'https://erp.example.test/pay?securekey=abc']]);

    $named = DolibarrServer::tool(GetOrders::class, ['fields' => 'id,online_payment_url'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,online_payment_url')
        ->and($named['items'][0])->toBe(['id' => '1', 'online_payment_url' => 'https://erp.example.test/pay?securekey=abc']);
});

it('refuses a misspelt field, naming it', function () {
    $this->dolibarr->respond('GET', 'orders', $this->dolibarrFixture('order/list-with-lines'));

    DolibarrServer::tool(GetOrders::class, ['fields' => 'id,ref,lines,line_count'])
        ->assertHasErrors(['Unknown field(s): line_count.']);
});

it('returns an empty page when Dolibarr finds no order', function () {
    $this->dolibarr->respond('GET', 'orders', []);

    DolibarrServer::tool(GetOrders::class, ['status' => 'closed'])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
});

it('keeps the other Dolibarr failures as errors', function () {
    $this->dolibarr->respond('GET', 'orders', new DolibarrApiException('Bad Request: Error when validating parameter sqlfilters', 400));

    DolibarrServer::tool(GetOrders::class, ['status' => 'draft'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 400): Bad Request: Error when validating parameter sqlfilters']);
});
