<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Entities\User;
use App\Mcp\McpContext;
use App\Mcp\Tools\Users\GetUserById;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->userId = McpContext::current()->identity->id;
});

it('returns the identity of the user only', function () {
    $user = $this->callTool(GetUserById::class, ['user_id' => $this->userId])->assertOk()->json();

    expect(array_keys($user))->toEqualCanonicalizing(User::IDENTITY)
        ->and($user['id'])->toBe((string) $this->userId)
        ->and($user['login'])->toBe(McpContext::current()->identity->login);
});

it('returns the professional fields that are named, dates formatted', function () {
    $user = $this->callTool(GetUserById::class, ['user_id' => $this->userId, 'fields' => 'id,job,office_phone,entity,datec,datem'])->assertOk()->json();

    expect(array_keys($user))->toEqualCanonicalizing(['id', 'job', 'office_phone', 'entity', 'datec', 'datem']);
    $this->assertNoRawTimestamps($user, 'user');
});

it('refuses personal and secret fields before calling Dolibarr', function () {
    $this->assertRefusedLocally(GetUserById::class, ['user_id' => $this->userId, 'fields' => 'login,iplastlogin,personal_email,api_key'], 'Field(s) not available for users: iplastlogin, personal_email, api_key.');
});

it('reports a user Dolibarr does not have', function () {
    $this->callTool(GetUserById::class, ['user_id' => 99999999])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses invalid ids before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(GetUserById::class, $arguments, $message);
})->with([
    'missing' => [[], 'user id'],
    'zero, the specimen' => [['user_id' => 0], 'user id'],
    'negative' => [['user_id' => -1], 'user id'],
    'login' => [['user_id' => 'admin'], 'user id'],
    'permissions' => [['user_id' => 1, 'includepermissions' => 1], 'Unknown argument(s): includepermissions.'],
]);
