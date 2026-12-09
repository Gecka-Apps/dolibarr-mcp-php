<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Sql;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Support\Settings;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use PDO;
use PDOException;
use Pdo\Mysql;

/**
 * Read-only access to the Dolibarr database over a runtime MySQL/MariaDB
 * connection built from the instance settings.
 *
 * The session is opened READ ONLY, with multiple statements disabled, and
 * every statement goes through SelectGuard first. The database account
 * should still be granted SELECT only.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class PdoSqlGateway implements SqlGateway
{
    public const string CONNECTION = 'dolibarr';

    public const array SSL_MODES = ['disabled', 'required', 'verify_ca', 'verify_identity'];

    protected ?ConnectionInterface $connection = null;

    protected ?string $fingerprint = null;

    /**
     * Create the gateway.
     */
    public function __construct(
        protected Settings $settings,
        protected DatabaseManager $db,
        protected Config $config,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function configured(): bool
    {
        return $this->settings->databaseConfigured();
    }

    /**
     * {@inheritDoc}
     */
    public function prefix(): string
    {
        return $this->settings->get(Settings::DB_PREFIX) ?? 'llx_';
    }

    /**
     * {@inheritDoc}
     */
    public function entity(): int
    {
        return (int) ($this->settings->get(Settings::DB_ENTITY) ?? 1);
    }

    /**
     * {@inheritDoc}
     *
     * @throws InvalidArgumentException when the SQL is not a single SELECT statement
     */
    public function select(string $sql, array $bindings = []): array
    {
        SelectGuard::assert($sql);

        if (! $this->configured()) {
            throw new SqlUnavailableException(__('The Dolibarr database is not configured.'));
        }

        if (! extension_loaded('pdo_mysql')) {
            throw new SqlUnavailableException(__('The pdo_mysql PHP extension is not installed.'));
        }

        try {
            $connection = $this->connection();
            $this->limitStatementTime($connection);
            $rows = $connection->select($sql, $bindings);
        } catch (PDOException $e) {
            throw new SqlUnavailableException($this->describe($e));
        }

        return array_map(fn(object $row): array => (array) $row, array_values($rows));
    }

    /**
     * Cap the execution time of the session's statements at the configured
     * number of seconds, zero leaving them unbounded.
     *
     * MariaDB reads max_statement_time in seconds, MySQL reads
     * max_execution_time in milliseconds and knows no max_statement_time.
     * The limit is set before every query so that a reconnection does not
     * drop it.
     */
    protected function limitStatementTime(ConnectionInterface $connection): void
    {
        $seconds = (int) $this->config->get('dolibarr.sql.statement_timeout', 30);

        if ($seconds <= 0) {
            return;
        }

        $connection->statement($connection instanceof MySqlConnection && $connection->isMaria()
            ? "SET SESSION max_statement_time = {$seconds}"
            : 'SET SESSION max_execution_time = ' . $seconds * 1000);
    }

    /**
     * Connection for the current settings, rebuilt when they change.
     */
    protected function connection(): ConnectionInterface
    {
        $config = $this->connectionConfig();
        $fingerprint = hash('sha256', serialize($config));

        if ($this->connection === null || $this->fingerprint !== $fingerprint) {
            $this->connection = $this->db->build($config);
            $this->fingerprint = $fingerprint;
        }

        return $this->connection;
    }

    /**
     * Laravel connection configuration from the instance settings.
     *
     * strict is off so the session keeps the permissive sql_mode
     * Dolibarr's own queries are written for (no ONLY_FULL_GROUP_BY, no
     * NO_BACKSLASH_ESCAPES).
     *
     * @return array<string, mixed>
     */
    protected function connectionConfig(): array
    {
        return [
            'name' => self::CONNECTION,
            'driver' => 'mysql',
            'host' => $this->settings->get(Settings::DB_HOST),
            'port' => (int) ($this->settings->get(Settings::DB_PORT) ?? 3306),
            'database' => $this->settings->get(Settings::DB_DATABASE),
            'username' => $this->settings->get(Settings::DB_USERNAME),
            'password' => $this->settings->get(Settings::DB_PASSWORD) ?? '',
            'charset' => 'utf8mb4',
            'prefix' => '',
            'strict' => false,
            'options' => $this->pdoOptions(),
        ];
    }

    /**
     * PDO options: read-only session, single statements, connect timeout
     * and TLS.
     *
     * @return array<int, mixed>
     */
    protected function pdoOptions(): array
    {
        return [
            Mysql::ATTR_INIT_COMMAND => 'SET SESSION TRANSACTION READ ONLY',
            Mysql::ATTR_MULTI_STATEMENTS => false,
            PDO::ATTR_TIMEOUT => (int) $this->config->get('dolibarr.sql.connect_timeout', 10),
        ] + $this->sslOptions();
    }

    /**
     * TLS options of the configured SSL mode.
     *
     * mysqlnd starts TLS only when a CA, certificate, key or cipher is set,
     * so "required" passes the CA bundle with verification off. When TLS is
     * requested and the server does not offer it, mysqlnd refuses to
     * connect instead of falling back to clear text.
     *
     * mysqlnd checks the chain and the host name together: verify_ca
     * therefore also checks the host name, like verify_identity.
     *
     * @return array<int, mixed>
     *
     * @throws SqlUnavailableException on an unknown mode
     */
    protected function sslOptions(): array
    {
        $mode = $this->settings->get(Settings::DB_SSL_MODE) ?? 'disabled';

        return match ($mode) {
            'disabled' => [],
            'required' => [
                Mysql::ATTR_SSL_CA => $this->caBundle(),
                Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
            'verify_ca', 'verify_identity' => [
                Mysql::ATTR_SSL_CA => $this->caBundle(),
                Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
            ],
            default => throw new SqlUnavailableException(
                "Unknown database SSL mode \"{$mode}\", expected one of: " . implode(', ', self::SSL_MODES) . '.',
            ),
        };
    }

    /**
     * CA bundle the server certificate is checked against: the configured
     * one, else the bundle OpenSSL uses by default.
     */
    protected function caBundle(): string
    {
        $configured = $this->config->get('dolibarr.sql.ssl_ca');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $ini = ini_get('openssl.cafile');

        return is_string($ini) && $ini !== '' ? $ini : openssl_get_cert_locations()['default_cert_file'];
    }

    /**
     * Driver error message, without the SQL Laravel appends to it and with
     * the password masked should the driver echo it.
     */
    protected function describe(PDOException $e): string
    {
        $message = $e instanceof QueryException && $e->getPrevious() !== null
            ? $e->getPrevious()->getMessage()
            : $e->getMessage();

        $password = $this->settings->get(Settings::DB_PASSWORD);
        if ($password !== null && $password !== '') {
            $message = str_replace($password, '********', $message);
        }

        return 'The Dolibarr database query failed: ' . $message;
    }
}
