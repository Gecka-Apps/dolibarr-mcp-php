<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Users\UpdateUser;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['user.user.creer']);
    $this->dolibarr->respond('PUT', 'users/1', $this->dolibarrFixture('user/detail'));
});

it('sends the given names and returns the identity of the user only', function () {
    $user = DolibarrServer::tool(UpdateUser::class, ['user_id' => 1, 'lastname' => 'Doe', 'job' => 'Accountant'])->assertOk()->json();

    expect($this->dolibarr->calls)->toBe([['method' => 'PUT', 'path' => 'users/1', 'data' => ['lastname' => 'Doe', 'job' => 'Accountant']]])
        ->and(array_keys($user))->toEqualCanonicalizing(['id', 'login', 'firstname', 'lastname', 'email', 'status', 'admin']);
});

it('refuses a call without anything to change', function () {
    DolibarrServer::tool(UpdateUser::class, ['user_id' => 1])->assertHasErrors(['Nothing to change: give at least one of lastname, firstname, job.']);

    expect($this->dolibarr->calls)->toBe([]);
});

it('refuses the fields that grant privileges or take over the account', function (string $field, mixed $value) {
    DolibarrServer::tool(UpdateUser::class, ['user_id' => 1, $field => $value])->assertHasErrors(["Unknown argument(s): {$field}."]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'admin' => ['admin', 1],
    'login' => ['login', 'admin'],
    'email' => ['email', 'attacker@example.test'],
    'password' => ['pass', 'secret'],
    'status' => ['status', 1],
    'entity' => ['entity', 0],
    'supervisor' => ['fk_user', 3],
    'third party' => ['socid', 0],
]);

it('refuses names longer than their columns', function () {
    DolibarrServer::tool(UpdateUser::class, ['user_id' => 1, 'firstname' => str_repeat('x', 51)])->assertHasErrors(['firstname']);
});
