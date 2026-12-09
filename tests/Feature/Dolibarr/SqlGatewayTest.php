<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Dolibarr\Sql\PdoSqlGateway;
use App\Support\Settings;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\MySqlConnection;
use Pdo\Mysql;

/**
 * Store database settings pointing at a port where nothing listens.
 */
function configureDolibarrDatabase(array $overrides = []): void
{
    $settings = app(Settings::class);

    foreach (array_replace([
        Settings::DB_HOST => '127.0.0.1',
        Settings::DB_PORT => '9',
        Settings::DB_DATABASE => 'dolibarr',
        Settings::DB_USERNAME => 'mcp_reader',
        Settings::DB_PASSWORD => 'Pa55-w0rd-n0t-to-leak',
    ], $overrides) as $key => $value) {
        $settings->set($key, $value);
    }
}

/**
 * Gateway exposing the connection configuration it builds.
 */
function inspectableGateway(): PdoSqlGateway
{
    return new class (app(Settings::class), app('db'), app('config')) extends PdoSqlGateway {
        /**
         * @return array<string, mixed>
         */
        public function exposedConfig(): array
        {
            return $this->connectionConfig();
        }
    };
}

/**
 * Gateway running its queries on the given connection.
 */
function gatewayOn(ConnectionInterface $connection): PdoSqlGateway
{
    return new class ($connection, app(Settings::class), app('db'), app('config')) extends PdoSqlGateway {
        public function __construct(private ConnectionInterface $fake, Settings $settings, DatabaseManager $db, Config $config)
        {
            parent::__construct($settings, $db, $config);
        }

        protected function connection(): ConnectionInterface
        {
            return $this->fake;
        }
    };
}

it('caps the statement time before each query, in the unit of the server', function (bool $maria, int $timeout, string $statement) {
    config(['dolibarr.sql.statement_timeout' => $timeout]);
    configureDolibarrDatabase();

    $connection = Mockery::mock(MySqlConnection::class);
    $connection->shouldReceive('isMaria')->andReturn($maria);
    $connection->shouldReceive('statement')->once()->with($statement)->ordered()->andReturnTrue();
    $connection->shouldReceive('select')->once()->with('SELECT rowid FROM llx_facture WHERE entity = ?', [1])->ordered()
        ->andReturn([(object) ['rowid' => 7]]);

    expect(gatewayOn($connection)->select('SELECT rowid FROM llx_facture WHERE entity = ?', [1]))->toBe([['rowid' => 7]]);
})->with([
    'MariaDB, in seconds' => [true, 30, 'SET SESSION max_statement_time = 30'],
    'MySQL, in milliseconds' => [false, 5, 'SET SESSION max_execution_time = 5000'],
]);

it('leaves the statement time unbounded when the timeout is zero', function () {
    config(['dolibarr.sql.statement_timeout' => 0]);
    configureDolibarrDatabase();

    $connection = Mockery::mock(MySqlConnection::class);
    $connection->shouldNotReceive('statement');
    $connection->shouldReceive('select')->once()->andReturn([]);

    expect(gatewayOn($connection)->select('SELECT 1'))->toBe([]);
});

it('is bound to the contract', function () {
    expect(app(SqlGateway::class))->toBeInstanceOf(PdoSqlGateway::class);
});

it('reports an unconfigured database', function () {
    $gateway = app(SqlGateway::class);

    expect($gateway->configured())->toBeFalse()
        ->and(fn() => $gateway->select('SELECT 1'))
        ->toThrow(SqlUnavailableException::class, 'not configured');
});

it('refuses non-SELECT statements before anything else', function () {
    expect(fn() => app(SqlGateway::class)->select('DELETE FROM llx_facture'))
        ->toThrow(InvalidArgumentException::class, 'Only SELECT');
});

it('defaults the prefix and the entity', function () {
    $gateway = app(SqlGateway::class);

    expect($gateway->prefix())->toBe('llx_')
        ->and($gateway->entity())->toBe(1);

    app(Settings::class)->set(Settings::DB_PREFIX, 'doli_');
    app(Settings::class)->set(Settings::DB_ENTITY, '3');

    expect($gateway->prefix())->toBe('doli_')
        ->and($gateway->entity())->toBe(3);
});

it('builds a read-only connection from the settings', function () {
    configureDolibarrDatabase([Settings::DB_PORT => '3307']);

    $config = inspectableGateway()->exposedConfig();

    expect($config)->toMatchArray([
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 3307,
        'database' => 'dolibarr',
        'username' => 'mcp_reader',
        'password' => 'Pa55-w0rd-n0t-to-leak',
        'prefix' => '',
    ])
        ->and($config['options'][Mysql::ATTR_INIT_COMMAND])->toBe('SET SESSION TRANSACTION READ ONLY')
        ->and($config['options'][Mysql::ATTR_MULTI_STATEMENTS])->toBeFalse()
        ->and($config['options'])->not->toHaveKey(Mysql::ATTR_SSL_CA);
});

it('maps the SSL modes to PDO options', function (string $mode, bool $verify) {
    config(['dolibarr.sql.ssl_ca' => '/etc/ssl/dolibarr-ca.pem']);
    configureDolibarrDatabase([Settings::DB_SSL_MODE => $mode]);

    $options = inspectableGateway()->exposedConfig()['options'];

    expect($options[Mysql::ATTR_SSL_CA])->toBe('/etc/ssl/dolibarr-ca.pem')
        ->and($options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT])->toBe($verify);
})->with([
    'required' => ['required', false],
    'verify_ca' => ['verify_ca', true],
    'verify_identity' => ['verify_identity', true],
]);

it('falls back to the system CA bundle', function () {
    configureDolibarrDatabase([Settings::DB_SSL_MODE => 'required']);

    expect(inspectableGateway()->exposedConfig()['options'][Mysql::ATTR_SSL_CA])->toBeString()->not->toBeEmpty();
});

it('refuses an unknown SSL mode', function () {
    configureDolibarrDatabase([Settings::DB_SSL_MODE => 'preferred']);

    expect(fn() => app(SqlGateway::class)->select('SELECT 1'))
        ->toThrow(SqlUnavailableException::class, 'Unknown database SSL mode');
});

it('wraps connection failures without the password', function () {
    config(['dolibarr.sql.connect_timeout' => 2]);
    configureDolibarrDatabase();

    try {
        app(SqlGateway::class)->select('SELECT 1');
        $this->fail('No exception was thrown.');
    } catch (SqlUnavailableException $e) {
        expect($e->getMessage())->toStartWith('The Dolibarr database query failed: SQLSTATE')
            ->and($e->getMessage())->not->toContain('Pa55-w0rd-n0t-to-leak')
            ->and($e->getMessage())->not->toContain('SELECT 1')
            ->and($e->getPrevious())->toBeNull();
    }
});
