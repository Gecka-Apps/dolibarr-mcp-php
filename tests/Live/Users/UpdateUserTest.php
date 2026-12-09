<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Entities\User;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\Tools\Users\UpdateUser;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->login = 'mcp-live-test-' . Str::lower(Str::random(6));
    $this->userId = (int) $this->raw->post('users', ['login' => $this->login, 'lastname' => 'MCP live test users', 'email' => "{$this->login}@example.test"]);
});

afterEach(function () {
    if (isset($this->userId)) {
        $this->raw->delete("users/{$this->userId}");
        fwrite(STDERR, "Live suite: created and deleted user {$this->userId}\n");

        expect(fn() => $this->raw->get("users/{$this->userId}"))->toThrow(DolibarrApiException::class);
    }
});

it('changes the names and the job title only, and returns the identity', function () {
    $user = $this->callTool(UpdateUser::class, ['user_id' => $this->userId, 'lastname' => 'MCP live test renamed', 'firstname' => 'Jane', 'job' => 'Auditor'])
        ->assertOk()
        ->json();

    expect(array_keys($user))->toEqualCanonicalizing(User::IDENTITY)
        ->and($user)->toMatchArray(['lastname' => 'MCP live test renamed', 'firstname' => 'Jane', 'login' => $this->login, 'admin' => '0'])
        ->and($this->raw->get("users/{$this->userId}"))->toMatchArray([
            'job' => 'Auditor',
            'login' => $this->login,
            'email' => "{$this->login}@example.test",
            'admin' => '0',
            'status' => '1',
        ]);
});

it('reports a user Dolibarr does not have', function () {
    $this->callTool(UpdateUser::class, ['user_id' => 99999999, 'lastname' => 'x'])->assertHasErrors(['Dolibarr refused the request (HTTP 404)']);
});

it('refuses the fields that grant privileges or take over the account before calling Dolibarr', function (string $field, mixed $value) {
    $this->assertRefusedLocally(UpdateUser::class, ['user_id' => $this->userId, $field => $value], "Unknown argument(s): {$field}.");
})->with([
    'admin' => ['admin', 1],
    'login' => ['login', 'admin2'],
    'email' => ['email', 'attacker@example.test'],
    'password' => ['pass', 'Secret123!'],
    'status' => ['status', 0],
    'statut' => ['statut', 0],
    'entity' => ['entity', 0],
    'supervisor' => ['fk_user', 1],
    'external user' => ['socid', 1],
    'API key' => ['api_key', 'x'],
]);

it('refuses invalid payloads before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(UpdateUser::class, ['user_id' => $this->userId, ...$arguments], $message);
})->with([
    'nothing to change' => [[], 'Nothing to change: give at least one of lastname, firstname, job.'],
    'empty last name' => [['lastname' => ''], 'lastname'],
    'first name too long' => [['firstname' => str_repeat('x', 51)], 'firstname'],
    'job as a number' => [['job' => 12], 'job'],
]);
