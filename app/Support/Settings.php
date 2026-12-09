<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support;

use App\Models\Setting;

/**
 * Read and write access to the instance settings.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Settings
{
    public const DOLIBARR_URL = 'dolibarr_url';

    public const DOLIBARR_TIMEZONE = 'dolibarr_timezone';

    public const DB_HOST = 'db_host';

    public const DB_PORT = 'db_port';

    public const DB_DATABASE = 'db_database';

    public const DB_USERNAME = 'db_username';

    public const DB_PASSWORD = 'db_password';

    public const DB_PREFIX = 'db_prefix';

    public const DB_SSL_MODE = 'db_ssl_mode';

    public const DB_ENTITY = 'db_entity';

    /** @var array<string, string|null> */
    protected array $loaded = [];

    /**
     * Value of a setting, or the default when it is unset.
     */
    public function get(string $key, ?string $default = null): ?string
    {
        if (! array_key_exists($key, $this->loaded)) {
            $this->loaded[$key] = Setting::query()->find($key)?->value;
        }

        return $this->loaded[$key] ?? $default;
    }

    /**
     * Store a setting. Null removes it.
     */
    public function set(string $key, ?string $value): void
    {
        if ($value === null) {
            Setting::query()->whereKey($key)->delete();
        } else {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }

        $this->loaded[$key] = $value;
    }

    /**
     * Base URL of the Dolibarr REST API, ending in /api/index.php, without
     * a trailing slash. Null until the server is installed.
     */
    public function dolibarrUrl(): ?string
    {
        return $this->get(self::DOLIBARR_URL);
    }

    /**
     * PHP time zone of the Dolibarr server, such as Pacific/Noumea. Null
     * while the administrator has not chosen one.
     */
    public function dolibarrTimezone(): ?string
    {
        return $this->get(self::DOLIBARR_TIMEZONE);
    }

    /**
     * Whether the installation step has been completed.
     */
    public function installed(): bool
    {
        return $this->dolibarrUrl() !== null;
    }

    /**
     * Whether the direct database access is configured.
     */
    public function databaseConfigured(): bool
    {
        return $this->get(self::DB_HOST) !== null
            && $this->get(self::DB_DATABASE) !== null
            && $this->get(self::DB_USERNAME) !== null;
    }
}
