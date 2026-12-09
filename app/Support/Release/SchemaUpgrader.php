<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use RuntimeException;

/**
 * Brings the database schema up to the version of the running code.
 *
 * The version the schema was last migrated to is kept in a small text file
 * next to the database, so a request whose code matches it costs one file
 * read and no query. Migrations run under an exclusive lock; requests that
 * arrive meanwhile wait for it, up to a bound.
 *
 * A schema recorded as newer than the code is left alone: an older release
 * still serving requests while a newer one takes over must neither run its
 * own migrations nor record its version over the newer one.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SchemaUpgrader
{
    /**
     * Create the upgrader.
     *
     * @param  string  $stateFile  file holding the recorded schema version
     * @param  string  $version  version of the running code
     * @param  int  $waitMilliseconds  how long a request waits for a migration run by another one
     */
    public function __construct(
        protected string $stateFile,
        protected string $version,
        protected int $waitMilliseconds = 10000,
    ) {}

    /**
     * Version the schema was last migrated to, or null if none is recorded.
     */
    public function recorded(): ?string
    {
        $recorded = is_file($this->stateFile) ? trim((string) file_get_contents($this->stateFile)) : '';

        return $recorded === '' ? null : $recorded;
    }

    /**
     * Whether the schema is at the version of the code, or newer.
     *
     * @phpstan-impure
     */
    public function upToDate(): bool
    {
        $recorded = $this->recorded();

        return $recorded !== null && version_compare($recorded, $this->version, '>=');
    }

    /**
     * Run the migrations unless the schema is up to date, then record the
     * version of the code. A failed migration records nothing, so the next
     * request tries again.
     *
     * @param  callable(): void  $migrate
     * @return bool whether this call ran the migrations
     *
     * @throws SchemaUpgradeInProgressException when another request holds the lock past the wait bound
     */
    public function upgrade(callable $migrate): bool
    {
        if ($this->upToDate()) {
            return false;
        }

        $lock = $this->lock();

        try {
            clearstatcache(true, $this->stateFile);

            if ($this->upToDate()) {
                return false;
            }

            $migrate();
            $this->record();

            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Acquire the migration lock, polling so the wait stays bounded.
     *
     * @return resource
     */
    protected function lock()
    {
        $lock = @fopen($this->stateFile . '.lock', 'c');

        if ($lock === false) {
            throw new RuntimeException("Cannot open the migration lock {$this->stateFile}.lock.");
        }

        $deadline = hrtime(true) + $this->waitMilliseconds * 1_000_000;

        while (! flock($lock, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) >= $deadline) {
                fclose($lock);

                throw new SchemaUpgradeInProgressException();
            }

            usleep(100_000);
        }

        return $lock;
    }

    /**
     * Record the version of the code through a rename, so a concurrent
     * reader sees either the old or the new version.
     */
    protected function record(): void
    {
        $temporary = $this->stateFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (file_put_contents($temporary, $this->version . "\n") === false || ! rename($temporary, $this->stateFile)) {
            @unlink($temporary);

            throw new RuntimeException("Cannot record the schema version in {$this->stateFile}.");
        }
    }
}
