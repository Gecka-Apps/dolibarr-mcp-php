<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Contacts\GetContacts;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['societe.contact.lire']);
});

it('requests the first page sorted by id with the summary properties', function () {
    $this->dolibarr->respond('GET', 'contacts', $this->dolibarrFixture('contact/list'));

    $page = DolibarrServer::tool(GetContacts::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'contacts',
        'data' => [
            'limit' => 20,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => 'id,firstname,lastname,email,phone_pro,phone_mobile,poste,socid,statut',
        ],
    ]])
        ->and($page['count'])->toBe(3)
        ->and($page['items'][0])->toBe($this->dolibarrFixture('contact/list')[0]);
});

it('filters on a third party through sqlfilters, never through thirdparty_ids', function (bool $seesAll) {
    $this->actAsMcpUser($this->mcpUser(), $seesAll ? ['societe.contact.lire', 'societe.client.voir'] : ['societe.contact.lire']);

    DolibarrServer::tool(GetContacts::class, ['socid' => 12])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sqlfilters' => '(t.fk_soc:=:12)'])
        ->and($this->dolibarr->calls[0]['data'])->not->toHaveKey('thirdparty_ids');
})->with(['user seeing every third party' => true, 'user restricted to their own third parties' => false]);

it('sorts by an output field through its column', function (string $field, string $column) {
    DolibarrServer::tool(GetContacts::class, ['limit' => 5, 'page' => 2, 'sortfield' => $field, 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['limit' => 5, 'page' => 1, 'sortfield' => $column, 'sortorder' => 'DESC']);
})->with([
    'last name' => ['lastname', 't.lastname'],
    'professional phone' => ['phone_pro', 't.phone'],
    'third party' => ['socid', 't.fk_soc'],
    'modification date' => ['date_modification', 't.tms'],
]);

it('narrows the request and the result to the requested fields, formatting dates', function () {
    $this->dolibarr->respond('GET', 'contacts', [['id' => '1', 'lastname' => 'Doe', 'date_creation' => 1493941259, 'birthday' => '']]);

    DolibarrServer::tool(GetContacts::class, ['fields' => 'id,lastname,date_creation,birthday'])
        ->assertSee('{"count":1,"page":1,"items":[{"id":"1","lastname":"Doe","date_creation":"2017-05-05T10:40:59+11:00","birthday":null}]}');

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,lastname,date_creation,birthday');
});

it('refuses the requested fields no contact carries', function () {
    $this->dolibarr->respond('GET', 'contacts', [['id' => '1', 'lastname' => 'Doe']]);

    DolibarrServer::tool(GetContacts::class, ['fields' => 'id,phone'])->assertHasErrors(['Unknown field(s): phone.']);
});

it('returns an empty page when Dolibarr finds no contact', function (mixed $answer) {
    $this->dolibarr->respond('GET', 'contacts', $answer);

    DolibarrServer::tool(GetContacts::class, ['socid' => 999])
        ->assertOk()
        ->assertSee('{"count":0,"page":1,"items":[]}');
})->with([
    'empty list' => [[]],
    'not found' => [new DolibarrApiException('Not Found: No contacts found', 404)],
]);

it('refuses invalid arguments before calling Dolibarr', function (array $arguments, string $message) {
    DolibarrServer::tool(GetContacts::class, $arguments)->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'third party 0' => [['socid' => 0], 'socid'],
    'third party list' => [['socid' => '1,2'], 'socid'],
    'limit above the maximum' => [['limit' => 101], 'limit'],
    'sort field outside the list' => [['sortfield' => 't.lastname'], 'The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('contact')->sortFields()) . '.'],
    'thirdparty_ids' => [['thirdparty_ids' => '1'], 'Unknown argument(s): thirdparty_ids. Accepted: limit, page, fields, sortfield, sortorder, socid.'],
]);

it('turns a Dolibarr failure into an error result', function () {
    $this->dolibarr->respond('GET', 'contacts', new DolibarrApiException('No permission to read contacts', 403));

    DolibarrServer::tool(GetContacts::class)->assertHasErrors(['Dolibarr refused the request (HTTP 403): No permission to read contacts']);
});
