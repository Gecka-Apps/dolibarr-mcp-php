<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\Users\CreateUser;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Live\Support\InteractsWithLiveDolibarr;
use Tests\Live\Support\RecordingClient;

uses(InteractsWithLiveDolibarr::class);

beforeEach(function () {
    $this->connectToLiveDolibarr();
    $this->created = [];

    // Act as the non-administrator of DOLIBARR_LIVE_RESTRICTED_KEY, who
    // holds the user creation right, and return a client on its key.
    $this->connectAsRestrictedUser = function (): DolibarrClient {
        $key = env('DOLIBARR_LIVE_RESTRICTED_KEY');

        if (! is_string($key) || $key === '') {
            $this->markTestSkipped('DOLIBARR_LIVE_RESTRICTED_KEY is not set.');
        }

        $identity = app(IdentityResolver::class)->resolve($key, env('DOLIBARR_LIVE_URL'), fresh: true);
        $user = User::factory()->create(['dolibarr_id' => $identity->id, 'login' => $identity->login, 'api_key' => $key, 'can_write' => true])->refresh();
        $client = app(DolibarrClientFactory::class)->forKey($key, env('DOLIBARR_LIVE_URL'));
        $this->dolibarr = new RecordingClient($client);
        app()->instance(McpContext::class, new McpContext($user, $identity, $this->dolibarr, McpContext::current()->version));

        expect($identity->admin)->toBeFalse()
            ->and($identity->hasRight('user.user.creer'))->toBeTrue();

        return $client;
    };
});

afterEach(function () {
    foreach ($this->created ?? [] as $id) {
        $this->raw->delete("users/{$id}");
        fwrite(STDERR, "Live suite: created and deleted user {$id}\n");

        expect(fn() => $this->raw->get("users/{$id}"))->toThrow(DolibarrApiException::class);
    }
});

it('creates an active ordinary user without password from identity fields', function () {
    $login = 'mcp-live-test-' . Str::lower(Str::random(6));
    $result = $this->callTool(CreateUser::class, [
        'login' => $login,
        'lastname' => 'MCP live test users',
        'firstname' => 'Jane',
        'email' => "{$login}@example.test",
        'job' => 'Tester',
    ])->assertOk()->json();

    expect($result['id'])->toBeInt();
    $this->created[] = $result['id'];

    expect($this->raw->get("users/{$result['id']}"))->toMatchArray([
        'login' => $login,
        'lastname' => 'MCP live test users',
        'firstname' => 'Jane',
        'email' => "{$login}@example.test",
        'job' => 'Tester',
        'admin' => '0',
        'status' => '1',
        'socid' => null,
        'pass_crypted' => null,
    ]);
});

it('creates a user from a login and a last name only', function () {
    $login = 'mcp-live-test-' . Str::lower(Str::random(6));
    $result = $this->callTool(CreateUser::class, ['login' => $login, 'lastname' => 'MCP live test users'])->assertOk()->json();
    $this->created[] = $result['id'];

    expect($this->raw->get("users/{$result['id']}"))->toMatchArray(['login' => $login, 'admin' => '0']);
});

it('creates only ordinary users for a non-administrator, whatever Dolibarr itself allows', function () {
    $version = McpContext::current()->version;
    $client = ($this->connectAsRestrictedUser)();
    $login = 'mcp-live-test-' . Str::lower(Str::random(6));

    if (! $version->atLeast('22.0.5')) {
        // Dolibarr before 22.0.5 checks a right that does not exist: only
        // its administrators can create users, so the tool is not offered.
        $this->callTool(CreateUser::class, ['login' => $login, 'lastname' => 'MCP live test users'])->assertNotRegistered();

        return;
    }

    $result = $this->callTool(CreateUser::class, ['login' => $login, 'lastname' => 'MCP live test users'])->json();

    if (is_int($result['id'] ?? null)) {
        $this->created[] = $result['id'];
    }

    expect($this->raw->get("users/{$result['id']}")['admin'])->toBe('0');

    // The admin flag a non-administrator sends straight to the API, which
    // the tool keeps out of reach: 23.0.2 and later refuse it, older
    // versions create the user and their user model drops the flag.
    try {
        $id = (int) $client->post('users', ['login' => "{$login}-admin", 'lastname' => 'MCP live test users', 'admin' => 1]);
    } catch (DolibarrApiException $e) {
        expect($version->atLeast('23.0.2'))->toBeTrue("Dolibarr {$version} refused: {$e->getMessage()}")
            ->and($e->getMessage())->toContain('Only an admin user can modify the admin status');

        return;
    }

    $this->created[] = $id;

    expect($version->atLeast('23.0.2'))->toBeFalse("Dolibarr {$version} accepted the admin flag from a non-administrator.")
        ->and($this->raw->get("users/{$id}")['admin'])->toBe('0', "Dolibarr {$version} let a non-administrator create an administrator.");
});

it('reports a login already taken', function () {
    $login = 'mcp-live-test-' . Str::lower(Str::random(6));
    $this->created[] = $this->callTool(CreateUser::class, ['login' => $login, 'lastname' => 'MCP live test users'])->assertOk()->json()['id'];

    $this->callTool(CreateUser::class, ['login' => $login, 'lastname' => 'MCP live test users'])->assertHasErrors(['Dolibarr refused the request']);
});

it('refuses every field that grants privileges or credentials before calling Dolibarr', function (string $field, mixed $value) {
    $this->assertRefusedLocally(CreateUser::class, ['login' => 'mcp-live-test-x', 'lastname' => 'MCP live test users', $field => $value], "Unknown argument(s): {$field}.");
})->with([
    'admin' => ['admin', 1],
    'superadmin entity' => ['entity', 0],
    'password' => ['password', 'Secret123!'],
    'pass' => ['pass', 'Secret123!'],
    'API key' => ['api_key', 'abcdef'],
    'rights' => ['rights', ['user' => ['user' => ['creer' => 1]]]],
    'groups' => ['user_group_list', [1]],
    'supervisor' => ['fk_user', 1],
    'expense validator' => ['fk_user_expense_validator', 1],
    'leave validator' => ['fk_user_holiday_validator', 1],
    'external user' => ['socid', 1],
    'linked contact' => ['contact_id', 1],
    'linked member' => ['fk_member', 1],
    'disabled status' => ['statut', 0],
    'LDAP identifier' => ['ldap_sid', 'S-1'],
]);

it('refuses invalid identity values before calling Dolibarr', function (array $arguments, string $message) {
    $this->assertRefusedLocally(CreateUser::class, $arguments, $message);
})->with([
    'no login' => [['lastname' => 'Doe'], 'login'],
    'no last name' => [['login' => 'mcp-live-test-x'], 'lastname'],
    'login with an at sign' => [['login' => 'jane@doe', 'lastname' => 'Doe'], 'login'],
    'login with a comma' => [['login' => 'jane,doe', 'lastname' => 'Doe'], 'login'],
    'login with a quote' => [['login' => "o'brien", 'lastname' => 'Doe'], 'login'],
    'login with markup' => [['login' => '<b>jane</b>', 'lastname' => 'Doe'], 'login'],
    'login longer than the column' => [['login' => str_repeat('j', 51), 'lastname' => 'Doe'], 'login'],
    'last name longer than the column' => [['login' => 'mcp-live-test-x', 'lastname' => str_repeat('x', 51)], 'lastname'],
    'invalid email' => [['login' => 'mcp-live-test-x', 'lastname' => 'Doe', 'email' => 'not-an-email'], 'email'],
    'job longer than the column' => [['login' => 'mcp-live-test-x', 'lastname' => 'Doe', 'job' => str_repeat('x', 129)], 'job'],
]);
