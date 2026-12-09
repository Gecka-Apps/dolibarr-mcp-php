<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Users\GetUserById;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(), ['user.user.lire']);
    $this->dolibarr->respond('GET', 'users/1', $this->dolibarrFixture('user/detail'));
});

it('returns the identity of the user only', function () {
    $user = DolibarrServer::tool(GetUserById::class, ['user_id' => 1])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'GET', 'path' => 'users/1', 'data' => []]])
        ->and($user)->toEqualCanonicalizing([
            'id' => '1',
            'login' => 'Login 1',
            'firstname' => '',
            'lastname' => 'Lastname 1',
            'email' => '',
            'status' => '1',
            'admin' => '1',
        ]);
});

it('returns the professional fields that are named, dates formatted', function () {
    DolibarrServer::tool(GetUserById::class, ['user_id' => 1, 'fields' => 'login,datec,entity'])
        ->assertSee('{"entity":"0","login":"Login 1","datec":"2017-05-04T16:36:05+11:00"}');
});

it('refuses a personal or secret field before calling Dolibarr', function () {
    DolibarrServer::tool(GetUserById::class, ['user_id' => 1, 'fields' => 'login,iplastlogin,birth'])
        ->assertHasErrors(['Field(s) not available for users: iplastlogin, birth.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('reports a missing user', function () {
    $this->dolibarr->respond('GET', 'users/99', new DolibarrApiException('Not Found: User not found', 404));

    DolibarrServer::tool(GetUserById::class, ['user_id' => 99])->assertHasErrors(['Dolibarr refused the request (HTTP 404): Not Found: User not found']);
});

it('refuses an id that cannot exist', function (mixed $id) {
    DolibarrServer::tool(GetUserById::class, ['user_id' => $id])->assertHasErrors(['user id']);

    expect($this->dolibarr->calls)->toBe([]);
})->with([0, -3, 'admin']);
