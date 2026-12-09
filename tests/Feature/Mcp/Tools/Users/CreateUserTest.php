<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\Users\CreateUser;
use Tests\Feature\Mcp\Support\InteractsWithMcp;

uses(InteractsWithMcp::class);

beforeEach(function () {
    $this->fakeDolibarr();
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['user.user.creer']);
});

it('publishes identity arguments only', function () {
    $schema = DolibarrServer::tools()->definition('create_user')['inputSchema'];

    expect($schema['required'])->toBe(['login', 'lastname'])
        ->and(array_keys($schema['properties']))->toBe(['login', 'lastname', 'firstname', 'email', 'job']);
});

it('creates the user from the given identity fields', function () {
    $this->dolibarr->respond('POST', 'users', 42);

    DolibarrServer::tool(CreateUser::class, ['login' => 'j.doe', 'lastname' => 'Doe', 'firstname' => 'Jane', 'email' => 'jane@example.test', 'job' => 'Accountant'])
        ->assertOk()
        ->assertSee('{"id":42}');

    expect($this->dolibarr->calls)->toBe([[
        'method' => 'POST',
        'path' => 'users',
        'data' => ['login' => 'j.doe', 'lastname' => 'Doe', 'firstname' => 'Jane', 'email' => 'jane@example.test', 'job' => 'Accountant'],
    ]]);
});

it('refuses every field that grants privileges or credentials', function (string $field, mixed $value) {
    DolibarrServer::tool(CreateUser::class, ['login' => 'j.doe', 'lastname' => 'Doe', $field => $value])
        ->assertHasErrors(["Unknown argument(s): {$field}."]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'admin' => ['admin', 1],
    'entity' => ['entity', 0],
    'password' => ['password', 'secret'],
    'pass' => ['pass', 'secret'],
    'API key' => ['api_key', 'abc'],
    'rights' => ['rights', ['user' => ['user' => ['creer' => 1]]]],
    'groups' => ['user_group_list', [1]],
    'supervisor' => ['fk_user', 1],
    'expense validator' => ['fk_user_expense_validator', 1],
    'leave validator' => ['fk_user_holiday_validator', 1],
    'third party' => ['socid', 1],
    'contact' => ['contact_id', 1],
    'member' => ['fk_member', 1],
    'status' => ['statut', 1],
]);

it('refuses identity values Dolibarr would refuse or truncate', function (array $arguments, string $message) {
    DolibarrServer::tool(CreateUser::class, ['login' => 'j.doe', 'lastname' => 'Doe', ...$arguments])->assertHasErrors([$message]);

    expect($this->dolibarr->calls)->toBe([]);
})->with([
    'login with an at sign' => [['login' => 'jane@doe'], 'login'],
    'login with a quote' => [['login' => "o'brien"], 'login'],
    'login with a space' => [['login' => 'jane doe'], 'login'],
    'login longer than its column' => [['login' => str_repeat('j', 51)], 'login'],
    'empty lastname' => [['lastname' => ''], 'lastname'],
    'invalid email' => [['email' => 'jane'], 'email'],
]);

it('requires a login and a last name', function () {
    DolibarrServer::tool(CreateUser::class, ['firstname' => 'Jane'])->assertHasErrors(['login', 'lastname']);
});

it('is offered before Dolibarr 22.0.5 to administrators only, the only users it lets create users', function (bool $admin, bool $offered) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['user.user.creer'], new DolibarrVersion('22.0.4'), $admin);

    expect(in_array('create_user', DolibarrServer::tools()->names(), true))->toBe($offered);
})->with([
    'administrator' => [true, true],
    'user holding the right' => [false, false],
]);

it('is offered from Dolibarr 22.0.5 to a user holding the right', function (string $version) {
    $this->actAsMcpUser($this->mcpUser(['can_write' => true]), ['user.user.creer'], new DolibarrVersion($version));

    expect(DolibarrServer::tools()->names())->toContain('create_user');
})->with(['22.0.5', '23.0.0', '24.0.4']);

it('turns a refusal into an error result', function () {
    $this->dolibarr->respond('POST', 'users', new DolibarrApiException('Error creating: ErrorLoginAlreadyExists', 500));

    DolibarrServer::tool(CreateUser::class, ['login' => 'j.doe', 'lastname' => 'Doe'])
        ->assertHasErrors(['Dolibarr refused the request (HTTP 500): Error creating: ErrorLoginAlreadyExists']);
});
