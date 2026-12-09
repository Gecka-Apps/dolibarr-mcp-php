<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Projects\GetProjectContacts;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire', 'societe.client.voir']);
});

it('lists the contacts reduced to their identity and role', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', $this->dolibarrFixture('project/contacts'));

    $result = DolibarrServer::tool(GetProjectContacts::class, ['project_id' => 6])->assertOk()->json();

    expect($result['count'])->toBe(2)
        ->and(array_column($result['items'], 'source'))->toBe(['external', 'internal'])
        ->and($result['items'][1])->toBe([
            'source' => 'internal',
            'socid' => '-1',
            'id' => '6',
            'lastname' => 'Lastname 2',
            'firstname' => '',
            'email' => '',
            'statuscontact' => '1',
            'code' => 'PROJECTLEADER',
            'libelle' => 'Libelle 2',
            'status' => 4,
        ]);
});

it('leaves out the login, the address and the photo of a user', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', $this->dolibarrFixture('project/contacts'));

    $response = DolibarrServer::tool(GetProjectContacts::class, ['project_id' => 6])->assertOk();

    foreach (['login', 'address', 'zip', 'town', 'country', 'photo', 'gender', 'civility', 'rowid'] as $field) {
        $response->assertDontSee("\"{$field}\"");
    }
});

it('returns an empty list for a project without contacts', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', []);

    DolibarrServer::tool(GetProjectContacts::class, ['project_id' => 6])->assertOk()->assertSee('{"count":0,"items":[]}');
});

it('reports a project Dolibarr refuses', function () {
    $this->dolibarr->respond('GET', 'projects/6/contacts', new DolibarrApiException('Access not allowed for login jdoe', 403));

    DolibarrServer::tool(GetProjectContacts::class, ['project_id' => 6])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 403): Access not allowed for login jdoe']);
});

it('is not offered before Dolibarr 23, which lacks the endpoint', function () {
    $this->actAsMcpUser($this->mcpUser(), ['projet.lire'], new DolibarrVersion('22.0.5'));

    DolibarrServer::tool(GetProjectContacts::class, ['project_id' => 6])->assertNotRegistered();
});
