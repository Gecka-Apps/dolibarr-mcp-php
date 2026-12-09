<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\EntityDefinition;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Users\GetUsers;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

/** Fields of a user record no answer may carry. */
const GET_USERS_SECRET_FIELDS = [
    'iplastlogin', 'ippreviouslogin', 'datelastlogin', 'personal_email', 'personal_mobile', 'birth', 'signature',
    'salary', 'salaryextra', 'thm', 'tjm', 'pass_crypted', 'api_key', 'clicktodial_login', 'rights',
    'national_registration_number', 'address',
];

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['user.user.lire']);
});

it('requests the identity properties only and returns them', function () {
    $this->dolibarr->respond('GET', 'users', $this->dolibarrFixture('user/list'));

    $page = DolibarrServer::tool(GetUsers::class)->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'GET',
        'path' => 'users',
        'data' => ['limit' => 20, 'sortfield' => 't.rowid', 'sortorder' => 'ASC', 'properties' => 'id,login,firstname,lastname,email,status,admin'],
    ]])
        ->and($page['count'])->toBe(3);

    foreach ($page['items'] as $user) {
        expect(array_keys($user))->toEqualCanonicalizing(['id', 'login', 'firstname', 'lastname', 'email', 'status', 'admin']);
    }
});

it('keeps the identity even when Dolibarr ignores the properties', function () {
    $this->dolibarr->respond('GET', 'users', $this->dolibarrFixture('user/list'));

    $response = DolibarrServer::tool(GetUsers::class)->assertOk();

    foreach (GET_USERS_SECRET_FIELDS as $field) {
        $response->assertDontSee("\"{$field}\"");
    }
});

it('returns the professional fields that are named', function () {
    $this->dolibarr->respond('GET', 'users', $this->dolibarrFixture('user/list'));

    $page = DolibarrServer::tool(GetUsers::class, ['fields' => 'id,job,office_phone,datec'])->assertOk()->json();

    expect($this->dolibarr->calls[0]['data']['properties'])->toBe('id,job,office_phone,datec')
        ->and($page['items'][1])->toBe(['id' => '2', 'job' => 'Job 1', 'office_phone' => '+687000001', 'datec' => '2017-05-04T18:00:23+11:00']);
});

it('refuses a personal or secret field, before calling Dolibarr', function (string $fields, string $refused) {
    DolibarrServer::tool(GetUsers::class, ['fields' => $fields])
        ->assertHasErrors(["Field(s) not available for users: {$refused}. Available: " . implode(', ', EntityDefinition::of('user')->available()) . '.']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'last login address' => ['id,iplastlogin', 'iplastlogin'],
    'personal email and phone' => ['personal_email,login,personal_mobile', 'personal_email, personal_mobile'],
    'salary' => ['salary,thm,tjm', 'salary, thm, tjm'],
    'API key and password' => ['api_key,pass_crypted,pass', 'api_key, pass_crypted, pass'],
    'rights' => ['rights', 'rights'],
    'unknown' => ['bogus', 'bogus'],
]);

it('sorts by an identity field through its column and refuses the others', function () {
    DolibarrServer::tool(GetUsers::class, ['sortfield' => 'login', 'sortorder' => 'DESC'])->assertOk();

    expect($this->dolibarr->calls[0]['data'])->toMatchArray(['sortfield' => 't.login', 'sortorder' => 'DESC']);

    DolibarrServer::tool(GetUsers::class, ['sortfield' => 'api_key'])
        ->assertHasErrors(['The sortfield argument must be one of: ' . implode(', ', EntityDefinition::of('user')->sortFields()) . '.']);
});

it('refuses a filter argument', function () {
    DolibarrServer::tool(GetUsers::class, ['sqlfilters' => "(t.api_key:like:'%')"])->assertHasErrors(['Unknown argument(s): sqlfilters.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('returns an empty page past the last one', function () {
    $this->dolibarr->respond('GET', 'users', []);

    DolibarrServer::tool(GetUsers::class, ['page' => 50])->assertOk()->assertSee('{"count":0,"page":50,"items":[]}');
});
