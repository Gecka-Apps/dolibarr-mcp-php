<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\GetCustomers;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['societe.lire']);
});

it('requests the first page sorted by id with the summary properties', function () {
    $this->dolibarr->respond('GET', 'thirdparties', $this->dolibarrFixture('customer/list'));

    $page = DolibarrServer::tool(GetCustomers::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'thirdparties',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,name,name_alias,email,phone,status,client,fournisseur,town,zip,country_code,code_client',
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['page'])->toBe(1)
        ->and($page['items'][0])->toBe($this->dolibarrFixture('customer/list')[0]);
});

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetCustomers::class, ['limit' => 5, 'page' => 3, 'sortfield' => $field, 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'limit' => 5,
        'page' => 2,
        'sortfield' => $column,
        'sortorder' => 'DESC',
    ]);
})->with([
    'name' => ['name', 't.nom'],
    'creation date' => ['date_creation', 't.datec'],
    'country' => ['country_id', 't.fk_pays'],
]);

it('refuses a sort field that is not an output field, listing the accepted ones', function (string $sortfield) {
    DolibarrServer::tool(GetCustomers::class, ['sortfield' => $sortfield])
        ->assertHasErrors(['The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('customer')->sortFields()) . '.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with(['t.nom', 'nom', 'country_code']);

it('narrows both the request and the result to the requested fields', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => '141', 'name' => 'Name 1', 'date_creation' => 1770078602]]);

    DolibarrServer::tool(GetCustomers::class, ['fields' => 'id, name,date_creation'])
        ->assertSee('{"count":1,"page":1,"items":[{"id":"141","name":"Name 1","date_creation":"2026-02-03T11:30:02+11:00"}]}');

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,name,date_creation');
});

it('refuses the requested fields no customer carries, naming them', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => '141', 'name' => 'Name 1', 'fax' => null], ['id' => '138', 'name' => 'Name 2']]);

    DolibarrServer::tool(GetCustomers::class, ['fields' => 'id,bogus,name,fax,nme,bogus'])
        ->assertHasErrors(['Unknown field(s): bogus, nme.']);
});

it('refuses fields Dolibarr answers with empty objects for', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [[], []]);

    DolibarrServer::tool(GetCustomers::class, ['fields' => 'bogus'])
        ->assertHasErrors(['Unknown field(s): bogus.']);
});

it('keeps a field that is empty, or carried by some customers only', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => '141', 'fax' => null], ['id' => '138', 'url' => 'https://example.test']]);

    DolibarrServer::tool(GetCustomers::class, ['fields' => 'id,fax,url'])
        ->assertOk()
        ->assertSee('{"count":2,"page":1,"items":[{"id":"141","fax":null},{"id":"138","url":"https://example.test"}]}');
});

it('accepts any field on an empty page, which proves nothing', function () {
    $this->dolibarr->respond('GET', 'thirdparties', []);

    DolibarrServer::tool(GetCustomers::class, ['fields' => 'id,bogus'])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
});

it('refuses paging arguments out of bounds', function (array $arguments, string $message) {
    DolibarrServer::tool(GetCustomers::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'limit 0' => [['limit' => 0], 'limit'],
    'limit above the maximum' => [['limit' => 101], 'limit'],
    'page 0' => [['page' => 0], 'page'],
    'page whose offset overflows in Dolibarr' => [['page' => PHP_INT_MAX], 'page'],
    'sort order outside the schema' => [['sortorder' => 'SIDEWAYS'], 'The sortorder argument must be one of: ASC, DESC.'],
]);

it('refuses an argument the schema does not declare', function () {
    DolibarrServer::tool(GetCustomers::class, ['search' => 'acme'])
        ->assertHasErrors(['Unknown argument(s): search. Accepted: limit, page, fields, sortfield, sortorder.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('returns an empty page when Dolibarr finds no third party', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('Not Found: No third parties found', 404));

    DolibarrServer::tool(GetCustomers::class, ['page' => 4])
        ->assertOk()
        ->assertSee('{"count":0,"page":4,"items":[]}');
});

it('reports an answer Dolibarr gives outside its API', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('The Dolibarr URL redirects (HTTP 301) to https://erp.example.test/login.', 301));

    DolibarrServer::tool(GetCustomers::class)
        ->assertHasErrors(['Unexpected answer from Dolibarr (HTTP 301): The Dolibarr URL redirects (HTTP 301) to https://erp.example.test/login.']);
});

it('turns a Dolibarr failure into an error result', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('Access denied', 403));

    DolibarrServer::tool(GetCustomers::class)
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Access denied']);
});

it('reports an unreachable Dolibarr', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('Connection timed out'));

    DolibarrServer::tool(GetCustomers::class)
        ->assertHasErrors(['Dolibarr could not be reached: Connection timed out']);
});
