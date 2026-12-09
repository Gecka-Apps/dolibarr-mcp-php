<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Support\Arr;
use Mockery\MockInterface;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installServer();
    $this->admin = User::factory()->admin()->create(['api_key' => 'admin-key']);

    $this->configureDatabase = function (): void {
        $settings = app(Settings::class);
        $settings->set(Settings::DB_HOST, 'db.example.com');
        $settings->set(Settings::DB_PORT, '3307');
        $settings->set(Settings::DB_DATABASE, 'dolibarr');
        $settings->set(Settings::DB_USERNAME, 'reader');
        $settings->set(Settings::DB_PASSWORD, 'Sup3r-S3cret');
        $settings->set(Settings::DB_PREFIX, 'llx_');
        $settings->set(Settings::DB_SSL_MODE, 'required');
        $settings->set(Settings::DB_ENTITY, '1');
    };

    $this->payload = fn(array $db = []): array => [
        'dolibarr_url' => $this->dolibarrUrl,
        'timezone' => 'Pacific/Noumea',
        'db' => [
            'host' => 'db.example.com',
            'port' => 3306,
            'database' => 'dolibarr',
            'username' => 'reader',
            'prefix' => 'llx_',
            'ssl_mode' => 'verify_identity',
            'entity' => 2,
            ...$db,
        ],
    ];
});

it('shows an empty database configuration and no time zone', function () {
    $this->signIn($this->admin)
        ->getJson('/api/settings')
        ->assertOk()
        ->assertExactJson(['data' => [
            'dolibarr_url' => $this->dolibarrUrl,
            'timezone' => null,
            'db' => [
                'host' => null,
                'port' => null,
                'database' => null,
                'username' => null,
                'prefix' => null,
                'ssl_mode' => null,
                'entity' => null,
                'has_password' => false,
            ],
            'db_configured' => false,
        ]]);
});

it('shows the settings without the database password', function () {
    ($this->configureDatabase)();
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, 'Pacific/Noumea');

    $response = $this->signIn($this->admin)
        ->getJson('/api/settings')
        ->assertOk()
        ->assertExactJson(['data' => [
            'dolibarr_url' => $this->dolibarrUrl,
            'timezone' => 'Pacific/Noumea',
            'db' => [
                'host' => 'db.example.com',
                'port' => 3307,
                'database' => 'dolibarr',
                'username' => 'reader',
                'prefix' => 'llx_',
                'ssl_mode' => 'required',
                'entity' => 1,
                'has_password' => true,
            ],
            'db_configured' => true,
        ]]);

    $this->assertNoSecrets($response, 'Sup3r-S3cret', 'admin-key');
});

it('stores the database configuration', function () {
    $this->forbidResolve();

    $response = $this->signIn($this->admin)
        ->putJson('/api/settings', ($this->payload)(['password' => ' pass with spaces ']))
        ->assertOk()
        ->assertJsonPath('data.db.host', 'db.example.com')
        ->assertJsonPath('data.db.port', 3306)
        ->assertJsonPath('data.db.ssl_mode', 'verify_identity')
        ->assertJsonPath('data.db.entity', 2)
        ->assertJsonPath('data.db.has_password', true)
        ->assertJsonPath('data.db_configured', true);

    $this->assertNoSecrets($response, 'pass with spaces');
    expect((new Settings())->get(Settings::DB_PASSWORD))->toBe(' pass with spaces ');
});

it('keeps the password when the field is omitted', function () {
    ($this->configureDatabase)();
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', ($this->payload)(['port' => 3307, 'database' => 'erp']))
        ->assertOk()
        ->assertJsonPath('data.db.database', 'erp')
        ->assertJsonPath('data.db.has_password', true);

    expect((new Settings())->get(Settings::DB_PASSWORD))->toBe('Sup3r-S3cret');
});

it('refuses to keep the password for another host or port', function (array $db) {
    ($this->configureDatabase)();
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', ($this->payload)(['port' => 3307, ...$db]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('db.password');

    $settings = new Settings();
    expect($settings->get(Settings::DB_HOST))->toBe('db.example.com')
        ->and($settings->get(Settings::DB_PORT))->toBe('3307')
        ->and($settings->get(Settings::DB_PASSWORD))->toBe('Sup3r-S3cret');
})->with([
    'other host' => [['host' => 'attacker.example.net']],
    'other port' => [['port' => 3306]],
    'port left out' => [['port' => null]],
]);

it('moves the database to another host with a new or an empty password', function (string $password, ?string $stored) {
    ($this->configureDatabase)();
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', ($this->payload)(['host' => 'db2.example.com', 'password' => $password]))
        ->assertOk()
        ->assertJsonPath('data.db.host', 'db2.example.com');

    expect((new Settings())->get(Settings::DB_PASSWORD))->toBe($stored);
})->with([
    'new password' => ['N3w-S3cret', 'N3w-S3cret'],
    'no password' => ['', null],
]);

it('clears the password when the field is null or empty', function (?string $password) {
    ($this->configureDatabase)();
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', ($this->payload)(['password' => $password]))
        ->assertOk()
        ->assertJsonPath('data.db.has_password', false);

    expect((new Settings())->get(Settings::DB_PASSWORD))->toBeNull();
})->with([
    'null' => null,
    'empty' => '',
]);

it('clears the optional database fields left out', function () {
    ($this->configureDatabase)();
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [
            'dolibarr_url' => $this->dolibarrUrl,
            'timezone' => 'Pacific/Noumea',
            'db' => ['host' => 'db.example.com', 'database' => 'dolibarr', 'username' => 'reader', 'port' => 3307],
        ])
        ->assertOk()
        ->assertJsonPath('data.db.port', 3307)
        ->assertJsonPath('data.db.prefix', null)
        ->assertJsonPath('data.db.ssl_mode', null)
        ->assertJsonPath('data.db.entity', null)
        ->assertJsonPath('data.db.has_password', true);
});

it('removes the database configuration', function () {
    ($this->configureDatabase)();
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', ['dolibarr_url' => $this->dolibarrUrl, 'timezone' => null, 'db' => null])
        ->assertOk()
        ->assertJsonPath('data.db.host', null)
        ->assertJsonPath('data.db.has_password', false)
        ->assertJsonPath('data.db_configured', false);

    $settings = new Settings();
    expect($settings->databaseConfigured())->toBeFalse()
        ->and($settings->get(Settings::DB_PASSWORD))->toBeNull()
        ->and($settings->get(Settings::DB_PORT))->toBeNull();
});

it('changes the time zone without asking for a key or touching the stored ones', function () {
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, 'UTC');
    $other = User::factory()->create(['api_key' => 'other-key']);
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'timezone' => 'America/Martinique'])
        ->assertOk()
        ->assertJsonPath('data.timezone', 'America/Martinique');

    expect((new Settings())->dolibarrTimezone())->toBe('America/Martinique')
        ->and($this->admin->fresh()->api_key)->toBe('admin-key')
        ->and($other->fresh()->api_key)->toBe('other-key');
    $this->assertAuthenticatedAs($this->admin);
});

it('leaves the time zone unchosen when none is sent', function () {
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'timezone' => null])
        ->assertOk()
        ->assertJsonPath('data.timezone', null);

    expect((new Settings())->dolibarrTimezone())->toBeNull();
});

it('refuses a time zone PHP does not know, keeping the stored one', function (array $payload) {
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, 'Pacific/Noumea');
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('timezone');

    expect((new Settings())->dolibarrTimezone())->toBe('Pacific/Noumea');
})->with([
    'unknown zone' => fn() => [[...($this->payload)(), 'timezone' => 'Pacific/Atlantis']],
    'offset' => fn() => [[...($this->payload)(), 'timezone' => '+11:00']],
    'field left out' => fn() => [Arr::except(($this->payload)(), 'timezone')],
]);

it('validates the settings', function (array $payload, string $field) {
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'missing URL' => fn() => [[...($this->payload)(), 'dolibarr_url' => null], 'dolibarr_url'],
    'malformed URL' => fn() => [[...($this->payload)(), 'dolibarr_url' => 'nope'], 'dolibarr_url'],
    'missing database section' => fn() => [['dolibarr_url' => $this->dolibarrUrl], 'db'],
    'missing host' => fn() => [($this->payload)(['host' => null]), 'db.host'],
    'missing database' => fn() => [($this->payload)(['database' => '']), 'db.database'],
    'missing username' => fn() => [($this->payload)(['username' => null]), 'db.username'],
    'port out of range' => fn() => [($this->payload)(['port' => 70000]), 'db.port'],
    'unknown SSL mode' => fn() => [($this->payload)(['ssl_mode' => 'preferred']), 'db.ssl_mode'],
    'prefix with a quote' => fn() => [($this->payload)(['prefix' => "llx_'"]), 'db.prefix'],
    'entity zero' => fn() => [($this->payload)(['entity' => 0]), 'db.entity'],
]);

it('refuses a Dolibarr URL without https', function () {
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'http://new.example.com', 'api_key' => 'new-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('dolibarr_url');

    expect((new Settings())->dolibarrUrl())->toBe($this->dolibarrUrl);
});

it('moves to a new Dolibarr URL, erasing every stored key but no permission', function () {
    $other = User::factory()->create(['api_key' => 'other-key', 'can_write' => true, 'can_delete' => true, 'can_sql' => true]);
    $this->expectResolve('new-admin-key', 'https://new.example.com/api/index.php', $this->identity($this->admin->dolibarr_id));

    $response = $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://new.example.com/', 'api_key' => 'new-admin-key'])
        ->assertOk()
        ->assertJsonPath('data.dolibarr_url', 'https://new.example.com/api/index.php');

    $this->assertNoSecrets($response, 'new-admin-key', 'admin-key', 'other-key');
    expect((new Settings())->dolibarrUrl())->toBe('https://new.example.com/api/index.php');

    $other->refresh();
    expect($other->api_key)->toBeNull()
        ->and($other->api_key_hash)->toBeNull()
        ->and($other->can_write)->toBeTrue()
        ->and($other->can_delete)->toBeTrue()
        ->and($other->can_sql)->toBeTrue();

    $admin = $this->admin->fresh();
    expect($admin->api_key)->toBe('new-admin-key')
        ->and($admin->is_admin)->toBeTrue()
        ->and(User::query()->count())->toBe(2);
    $this->assertAuthenticatedAs($admin);
});

it('signs in the record of the new instance administrator', function (bool $existing) {
    $record = $existing ? User::factory()->create(['dolibarr_id' => 77, 'api_key' => 'old-key', 'can_write' => true, 'can_delete' => true]) : null;
    $this->expectResolve('new-admin-key', 'https://new.example.com/api/index.php', $this->identity(77, 'newboss'));

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://new.example.com', 'api_key' => 'new-admin-key'])
        ->assertOk();

    $user = User::query()->where('dolibarr_id', 77)->sole();
    expect($user->api_key)->toBe('new-admin-key')
        ->and($user->is_admin)->toBeTrue()
        ->and($user->login)->toBe('newboss')
        ->and($user->can_write)->toBe($existing)
        ->and($user->can_delete)->toBe($existing)
        ->and($this->admin->fresh()->api_key)->toBeNull();

    if ($record !== null) {
        expect($user->is($record))->toBeTrue();
    }

    $this->assertAuthenticatedAs($user);
})->with([
    'existing record' => true,
    'new record' => false,
]);

it('requires an administrator key of the new instance', function () {
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://new.example.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('api_key');

    expect((new Settings())->dolibarrUrl())->toBe($this->dolibarrUrl)
        ->and($this->admin->fresh()->api_key)->toBe('admin-key');
});

it('refuses the encrypted form of a key for a new Dolibarr URL before contacting it', function (string $key) {
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://new.example.com', 'api_key' => $key])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['api_key' => 'This is the encrypted form in which Dolibarr stores the key']);

    expect((new Settings())->dolibarrUrl())->toBe($this->dolibarrUrl);
})->with('encrypted api keys');

it('shows the reason a new Dolibarr URL fails on the URL field', function () {
    $this->expectResolve('new-key', 'https://new.example.com/api/index.php', new DolibarrApiException(
        'The Dolibarr URL redirects (HTTP 301) to https://www.new.example.com/api/index.php/users/info.',
        301,
        'it redirects to https://www.new.example.com/api/index.php/users/info. Enter the final address instead.',
    ));

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://new.example.com', 'api_key' => 'new-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['dolibarr_url' => 'Dolibarr answers with HTTP 301 at this URL: it redirects to https://www.new.example.com/api/index.php/users/info. Enter the final address instead.']);
});

it('does not check an unchanged Dolibarr URL written differently', function () {
    $this->forbidResolve();

    $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://erp.example.com/'])
        ->assertOk()
        ->assertJsonPath('data.dolibarr_url', $this->dolibarrUrl);

    expect($this->admin->fresh()->api_key)->toBe('admin-key');
});

it('refuses a new Dolibarr URL where the key does not prove an administrator', function (Throwable|bool $answer, string $field) {
    $other = User::factory()->create(['api_key' => 'other-key']);
    $this->expectResolve(
        'new-key',
        'https://new.example.com/api/index.php',
        $answer instanceof Throwable ? $answer : $this->identity(admin: $answer),
    );

    $response = $this->signIn($this->admin)
        ->putJson('/api/settings', [...($this->payload)(), 'dolibarr_url' => 'https://new.example.com', 'api_key' => 'new-key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    $this->assertNoSecrets($response, 'new-key');
    expect((new Settings())->dolibarrUrl())->toBe($this->dolibarrUrl)
        ->and((new Settings())->get(Settings::DB_HOST))->toBeNull()
        ->and($this->admin->fresh()->api_key)->toBe('admin-key')
        ->and($other->fresh()->api_key)->toBe('other-key');
})->with([
    'rejected key' => [new InvalidApiKeyException('Unauthorized', 401), 'api_key'],
    'unreachable' => [new DolibarrApiException('Timeout', 0), 'dolibarr_url'],
    'not an administrator' => [false, 'api_key'],
]);

it('reports a working database connection', function () {
    $this->mock(SqlGateway::class, function (MockInterface $mock): void {
        $mock->shouldReceive('select')->once()->with('SELECT 1')->andReturn([['1' => 1]]);
    });

    $this->signIn($this->admin)
        ->postJson('/api/settings/test-db')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonStructure(['ok', 'message']);
});

it('reports a failing database connection without the password', function () {
    ($this->configureDatabase)();
    $this->mock(SqlGateway::class, function (MockInterface $mock): void {
        $mock->shouldReceive('select')
            ->with('SELECT 1')
            ->andThrow(new SqlUnavailableException('Access denied for reader with Sup3r-S3cret'));
    });

    $response = $this->signIn($this->admin)
        ->postJson('/api/settings/test-db')
        ->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('message', 'Access denied for reader with ********');

    $this->assertNoSecrets($response, 'Sup3r-S3cret');
});
