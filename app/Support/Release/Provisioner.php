<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

/**
 * Creates what a freshly extracted site lacks before Laravel can boot: the
 * .env file with its own application key, the storage folders and the
 * SQLite database file.
 *
 * Runs before the framework, so it only relies on plain PHP. Concurrent
 * first requests serialise on a lock file, and every file appears through
 * a rename, complete: a request that skips the lock never reads half a
 * .env. The .env file is written last and marks a provisioned site.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Provisioner
{
    /**
     * Folders Laravel writes to, relative to the site root.
     */
    public const DIRECTORIES = [
        'storage/app/private',
        'storage/app/public',
        'storage/framework/cache/data',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/logs',
    ];

    /**
     * SQLite database, relative to the site root.
     */
    public const DATABASE = 'storage/database.sqlite';

    /**
     * Create the provisioner of a site root.
     */
    public function __construct(protected string $root) {}

    /**
     * Whether the site has its .env file and database. Two stat calls, run
     * on every request.
     */
    public function provisioned(): bool
    {
        return is_file($this->path('.env')) && is_file($this->path(self::DATABASE));
    }

    /**
     * Create whatever is missing. Existing files are never replaced.
     *
     * @throws SiteNotWritableException when a file or folder cannot be created
     */
    public function provision(): void
    {
        if ($this->provisioned()) {
            return;
        }

        $this->directory('storage/framework');

        $lock = @fopen($this->path('storage/framework/provision.lock'), 'c');

        if ($lock === false) {
            throw new SiteNotWritableException('storage/framework');
        }

        // Some network file systems refuse locks. The rename-based writes
        // still never expose a partial file; two racing requests would then
        // each generate a key and the last rename wins.
        flock($lock, LOCK_EX);

        try {
            clearstatcache();

            foreach (self::DIRECTORIES as $directory) {
                $this->directory($directory);
            }

            if (! is_file($this->path(self::DATABASE))) {
                $this->write(self::DATABASE, '');
            }

            if (! is_file($this->path('.env'))) {
                $this->write('.env', $this->environment());
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Contents of a new .env file.
     */
    public function environment(): string
    {
        $key = 'base64:' . base64_encode(random_bytes(32));

        return <<<ENV
            APP_NAME="Dolibarr MCP"
            APP_ENV=production
            APP_KEY={$key}
            APP_DEBUG=false

            # Public address of the server, such as https://mcp.example.com.
            # Left empty, the address of each request is used.
            APP_URL=

            LOG_CHANNEL=daily
            LOG_LEVEL=warning

            DB_CONNECTION=sqlite
            SESSION_DRIVER=database
            CACHE_STORE=database
            QUEUE_CONNECTION=sync

            ENV;
    }

    /**
     * Create a folder and its parents.
     */
    protected function directory(string $relative): void
    {
        $path = $this->path($relative);

        if (is_dir($path) || @mkdir($path, 0775, true) || is_dir($path)) {
            return;
        }

        throw new SiteNotWritableException($this->nearestExisting($relative));
    }

    /**
     * Write a file through a temporary name in the same folder, which gets
     * the final permissions before any content reaches it.
     */
    protected function write(string $relative, string $contents): void
    {
        $path = $this->path($relative);
        $temporary = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $folder = dirname($relative) === '.' ? '' : dirname($relative);

        $handle = @fopen($temporary, 'x');

        if ($handle === false) {
            throw new SiteNotWritableException($folder);
        }

        chmod($temporary, 0600);
        $written = fwrite($handle, $contents);
        fclose($handle);

        if ($written !== strlen($contents) || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new SiteNotWritableException($folder);
        }
    }

    /**
     * The closest existing ancestor of a missing path, relative to the
     * root, which is the folder that refused the creation.
     */
    protected function nearestExisting(string $relative): string
    {
        while ($relative !== '' && ! is_dir($this->path($relative))) {
            $parent = dirname($relative);
            $relative = $parent === '.' ? '' : $parent;
        }

        return $relative;
    }

    /**
     * Absolute path of a file relative to the site root.
     */
    protected function path(string $relative): string
    {
        return $relative === '' ? $this->root : $this->root . '/' . $relative;
    }
}
