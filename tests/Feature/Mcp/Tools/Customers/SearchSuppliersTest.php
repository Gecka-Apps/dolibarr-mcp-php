<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Customers\SearchSuppliers;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['societe.lire']);
});

it('searches the suppliers by name and alias', function () {
    $this->dolibarr->respond('GET', 'thirdparties', [['id' => '9', 'name' => "L'atelier", 'fournisseur' => '1']]);

    DolibarrServer::tool(SearchSuppliers::class, ['query' => "l'atelier", 'fields' => 'id,name,fournisseur'])
        ->assertOk()
        ->assertSee('{"count":1,"page":1,"items":[{"id":"9","name":"L\'atelier","fournisseur":"1"}]}');

    expect($this->dolibarr->calls[0]['data'])->toMatchArray([
        'sqlfilters' => "(t.fournisseur:=:1) and ((t.nom:like:'%l_atelier%') or (t.name_alias:like:'%l_atelier%'))",
    ]);
});

it('returns an empty page when Dolibarr finds no supplier', function () {
    $this->dolibarr->respond('GET', 'thirdparties', new DolibarrApiException('Not Found: No suppliers found', 404));

    DolibarrServer::tool(SearchSuppliers::class, ['query' => 'nothing'])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
});

it('requires a query', function () {
    DolibarrServer::tool(SearchSuppliers::class)->assertHasErrors(['query']);

    expect($this->dolibarr->calls)->toBe([]);
});
