<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

/**
 * Installs a newer release over the running site, in steps short enough
 * for a shared host that cuts every request after a few seconds.
 *
 * The administration interface starts an update, then asks for one step
 * after the other. Each step works until its time budget is spent and
 * records where it stopped in a state file, so any later request, from
 * the same page or another one, carries on from there. The phases are:
 *
 * - download: the signatures, then the zip in ranges;
 * - verify: the signatures, the layout and the version of the zip;
 * - extract: every entry but current.php, in time-bounded batches;
 * - switch: current.php, written through a rename.
 *
 * Steps never overlap: each holds an exclusive lock, and a request that
 * finds it taken only reads the state. Until the switch the running
 * release is left as it was, and nothing outside releases/<version>/,
 * public/ and the site root's .htaccess and current.php is written.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Updater
{
    public const DOWNLOAD = 'download';

    public const VERIFY = 'verify';

    public const EXTRACT = 'extract';

    public const SWITCH = 'switch';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /**
     * Phases of an update still under way.
     */
    public const RUNNING = [self::DOWNLOAD, self::VERIFY, self::EXTRACT, self::SWITCH];

    /**
     * The code does not run from a release extracted on a site.
     */
    public const NOT_DEPLOYED = 'not_deployed';

    /**
     * PHP cannot write the site root, releases/ or public/.
     */
    public const NOT_WRITABLE = 'not_writable';

    /**
     * The zip extension is missing.
     */
    public const NO_ZIP = 'no_zip';

    /**
     * PHP cannot open HTTPS connections.
     */
    public const NO_HTTPS = 'no_https';

    /**
     * The release ships no Ed25519 public key to verify with.
     */
    public const CANNOT_VERIFY = 'cannot_verify';

    /**
     * Seconds without a step after which an update under way counts as
     * abandoned and a new start replaces it.
     */
    public const ABANDONED_AFTER = 600;

    /**
     * Steps in a row that may die before saving their progress.
     */
    public const MAX_INTERRUPTIONS = 3;

    /**
     * Download attempts in a row that may fail on the network.
     */
    public const MAX_RETRIES = 3;

    protected const STATE = 'state.json';

    protected const LOCK = 'update.lock';

    protected const LAST = 'last.json';

    protected const STAGING = 'entry.tmp';

    protected const SIGNATURE_BYTES = 65536;

    protected const CHUNK_MIN = 262144;

    protected const CHUNK_START = 1048576;

    protected const CHUNK_MAX = 16777216;

    /**
     * Ratio between the uncompressed and the compressed size assumed
     * before the zip is there to tell.
     */
    protected const EXPANSION = 4;

    /**
     * Free space kept on top of what the update needs, in bytes.
     */
    protected const MARGIN = 20000000;

    /**
     * Create the updater.
     *
     * @param  string|null  $root  site root, null outside a deployed site
     * @param  string  $workspace  folder under storage/ for the state, the lock and the downloads
     * @param  string  $installed  version of the running release
     * @param  int  $stepSeconds  work done by one step, before the max_execution_time bound
     */
    public function __construct(
        protected ?string $root,
        protected string $workspace,
        protected string $installed,
        protected ReleaseSignature $signature,
        protected ReleaseSource $source,
        protected int $stepSeconds = 10,
    ) {}

    /**
     * Version of the running release.
     */
    public function installed(): string
    {
        return $this->installed;
    }

    /**
     * Algorithms this server can verify a release with.
     *
     * @return list<string>
     */
    public function verifiableWith(): array
    {
        return $this->signature->supported();
    }

    /**
     * Reasons this installation cannot update itself, empty when it can.
     *
     * @return list<self::NOT_DEPLOYED|self::NOT_WRITABLE|self::NO_ZIP|self::NO_HTTPS|self::CANNOT_VERIFY>
     */
    public function blockers(): array
    {
        $blockers = [];

        if ($this->root === null) {
            $blockers[] = self::NOT_DEPLOYED;
        } elseif (! $this->writable()) {
            $blockers[] = self::NOT_WRITABLE;
        }

        if (! $this->zipAvailable()) {
            $blockers[] = self::NO_ZIP;
        }

        if (! $this->httpsAvailable()) {
            $blockers[] = self::NO_HTTPS;
        }

        if (! in_array(ReleaseSignature::ED25519, $this->signature->supported(), true)) {
            $blockers[] = self::CANNOT_VERIFY;
        }

        return $blockers;
    }

    /**
     * The recorded update, finished ones excepted.
     *
     * @return array<string, mixed>|null
     */
    public function state(): ?array
    {
        $state = $this->readJson(self::STATE);

        return isset($state['phase'], $state['version']) ? $state : null;
    }

    /**
     * The update that installed the running release, when one did.
     *
     * @return array{version: string, from: string, verified_by: list<string>, finished_at: int}|null
     */
    public function lastUpdate(): ?array
    {
        $last = $this->readJson(self::LAST);

        /** @var array{version: string, from: string, verified_by: list<string>, finished_at: int}|null */
        return ($last['version'] ?? null) === $this->installed ? $last : null;
    }

    /**
     * Start an update to a release. An update already under way and not
     * abandoned is kept and returned instead.
     *
     * @return array<string, mixed>|null the state of the update
     *
     * @throws UpdateFailedException when the update cannot start
     */
    public function start(AvailableRelease $release): ?array
    {
        if ($this->blockers() !== []) {
            throw new UpdateFailedException('This installation cannot update itself.');
        }

        return $this->exclusively(function () use ($release): array {
            $state = $this->state();

            if ($this->running($state) && time() - (int) $state['updated_at'] < self::ABANDONED_AFTER) {
                return $state;
            }

            if (! $release->newerThan($this->installed)) {
                throw new UpdateFailedException('Version :version is not newer than the installed version :installed.', [
                    'version' => $release->version,
                    'installed' => $this->installed,
                ]);
            }

            foreach ($this->signature->supported() as $algorithm) {
                if (! isset($release->signatures[$algorithm])) {
                    throw new UpdateFailedException('Version :version is not signed with :algorithm.', [
                        'version' => $release->version,
                        'algorithm' => $algorithm,
                    ]);
                }
            }

            $this->ensureSpace($release->archive['size'] * (1 + self::EXPANSION));
            $this->clean();
            @unlink($this->path(self::STATE));

            $state = [
                'version' => $release->version,
                'from' => $this->installed,
                'phase' => self::DOWNLOAD,
                'release' => $release->toArray(),
                'downloaded' => 0,
                'chunk' => self::CHUNK_START,
                'retries' => 0,
                'started_at' => time(),
                'running_since' => null,
                'interruptions' => 0,
            ];

            $this->save($state);

            return $state;
        }, fn(): ?array => $this->state());
    }

    /**
     * Carry the update under way on for one time budget.
     *
     * @return array{array<string, mixed>|null, bool} the state, and whether another request held the lock
     */
    public function step(): array
    {
        return $this->exclusively(function (): array {
            $state = $this->state();

            if (! $this->running($state)) {
                return [$state, false];
            }

            // A step that dies, cut by the host, leaves running_since set.
            if ($state['running_since'] !== null && ++$state['interruptions'] >= self::MAX_INTERRUPTIONS) {
                return [$this->fail($state, new UpdateFailedException('The server stopped the update :count times in a row before it could record its progress.', [
                    'count' => (string) self::MAX_INTERRUPTIONS,
                ])), false];
            }

            $state['running_since'] = time();
            $this->save($state);

            $deadline = hrtime(true) + $this->budget() * 1_000_000_000;

            try {
                do {
                    [$state, $more] = match ($state['phase']) {
                        self::DOWNLOAD => $this->download($state, $deadline),
                        self::VERIFY => $this->verify($state),
                        self::EXTRACT => $this->extract($state, $deadline),
                        self::SWITCH => $this->activate($state),
                    };
                } while ($more && in_array($state['phase'], self::RUNNING, true) && hrtime(true) < $deadline);
            } catch (UpdateFailedException $e) {
                return [$this->fail($state, $e), false];
            } catch (Throwable $e) {
                report($e);

                return [$this->fail($state, new UpdateFailedException('The update failed: :reason', ['reason' => $e->getMessage()])), false];
            }

            if ($state['phase'] === self::DONE) {
                return [$state, false];
            }

            $state['running_since'] = null;
            $state['interruptions'] = 0;
            $this->save($state);

            return [$state, false];
        }, fn(): array => [$this->state(), true]);
    }

    /**
     * Download the signatures, then the zip range after range.
     *
     * @param  array<string, mixed>  $state
     * @return array{array<string, mixed>, bool}
     */
    protected function download(array $state, int $deadline): array
    {
        $release = AvailableRelease::fromArray($state['release']);
        $archive = $this->path(AvailableRelease::archiveName($release->version));

        try {
            foreach ($release->signatures as $algorithm => $asset) {
                $file = ReleaseSignature::fileName($archive, $algorithm);

                if (! is_file($file)) {
                    $this->put($file, $this->source->fetch($asset['url'], self::SIGNATURE_BYTES));
                }
            }

            $size = $release->archive['size'];
            clearstatcache(true, $archive);
            $have = is_file($archive) ? (int) filesize($archive) : 0;

            if ($have > $size) {
                @unlink($archive);
                $have = 0;
            }

            while ($have < $size) {
                $started = hrtime(true);
                [$bytes, $partial] = $this->source->range($release->archive['url'], $have, min($have + $state['chunk'], $size) - 1, $this->stepSeconds + 5);

                if (! $partial && strlen($bytes) === $size) {
                    $this->put($archive, $bytes);
                    $have = $size;
                } elseif ($partial && $bytes !== '' && $have + strlen($bytes) <= $size) {
                    $this->append($archive, $bytes);
                    $have += strlen($bytes);
                } else {
                    throw new UpdateFailedException('The release could not be downloaded: its size is not the announced one.');
                }

                $state['downloaded'] = $have;
                $state['retries'] = 0;
                $state['chunk'] = $this->nextChunk($state['chunk'], (hrtime(true) - $started) / 1e9);
                $this->save($state);

                if (hrtime(true) >= $deadline) {
                    break;
                }
            }
        } catch (ReleaseSourceException $e) {
            if ($e->transient() && ++$state['retries'] < self::MAX_RETRIES) {
                $this->save($state);

                return [$state, false];
            }

            throw new UpdateFailedException(match ($e->reason) {
                ReleaseSourceException::RATE_LIMITED => 'The release source refuses more requests for now. Try again later.',
                ReleaseSourceException::UNREACHABLE => 'The release source cannot be reached.',
                default => 'The release source sent an unexpected answer.',
            });
        }

        if ($have < $size) {
            return [$state, false];
        }

        $state['phase'] = self::VERIFY;

        return [$state, true];
    }

    /**
     * Verify the signatures of the zip, then its layout and version, and
     * record its hash for the following steps.
     *
     * @param  array<string, mixed>  $state
     * @return array{array<string, mixed>, bool}
     */
    protected function verify(array $state): array
    {
        $archive = $this->path(AvailableRelease::archiveName($state['version']));
        $signatures = [];

        foreach (ReleaseSignature::ALGORITHMS as $algorithm) {
            $file = ReleaseSignature::fileName($archive, $algorithm);

            if (is_file($file)) {
                $signatures[$algorithm] = (string) file_get_contents($file);
            }
        }

        try {
            $verifiedBy = $this->signature->verify($archive, $signatures);
        } catch (InvalidReleaseSignatureException $e) {
            throw new UpdateFailedException('The release was refused because its signature could not be verified: :reason', ['reason' => $e->getMessage()]);
        }

        $hash = (string) hash_file('sha256', $archive);
        $zip = new ReleaseArchive($archive);
        $contents = $zip->inspect($state['version']);

        if (! version_compare($state['version'], $this->installed, '>')) {
            throw new UpdateFailedException('Version :version is not newer than the installed version :installed.', [
                'version' => $state['version'],
                'installed' => $this->installed,
            ]);
        }

        $this->ensureSpace($contents['bytes']);

        $state['phase'] = self::EXTRACT;
        $state['verified_by'] = $verifiedBy;
        $state['hash'] = $hash;
        $state['entries'] = $zip->count();
        $state['next'] = 0;
        $this->save($state);

        return [$state, true];
    }

    /**
     * Extract the zip over the site root until the deadline.
     *
     * @param  array<string, mixed>  $state
     * @return array{array<string, mixed>, bool}
     */
    protected function extract(array $state, int $deadline): array
    {
        $next = $this->verified($state)->extract(
            (string) $this->root,
            $state['version'],
            $state['next'],
            $deadline,
            $this->path(self::STAGING),
            function (int $next) use (&$state): void {
                $state['next'] = $next;
                $this->save($state);
            },
        );

        $state['next'] = $next;

        if ($next >= $state['entries']) {
            $state['phase'] = self::SWITCH;
        }

        $this->save($state);

        return [$state, true];
    }

    /**
     * Write current.php through a temporary file renamed over it, which
     * switches the site to the new release, then clear the workspace.
     *
     * @param  array<string, mixed>  $state
     * @return array{array<string, mixed>, bool}
     */
    protected function activate(array $state): array
    {
        $zip = $this->verified($state);
        $contents = $zip->contents('current.php');
        $mode = $zip->mode('current.php', $state['version']);
        $current = $this->root . '/current.php';
        $temporary = $this->root . '/.current.php.' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($temporary, $contents) !== strlen($contents) || ! @chmod($temporary, $mode) || ! @rename($temporary, $current)) {
            @unlink($temporary);

            throw new UpdateFailedException('The web server cannot write :path.', ['path' => 'current.php']);
        }

        $state['phase'] = self::DONE;
        $state['running_since'] = null;
        $state['finished_at'] = time();

        $this->put($this->path(self::LAST), (string) json_encode([
            'version' => $state['version'],
            'from' => $state['from'],
            'verified_by' => $state['verified_by'],
            'finished_at' => $state['finished_at'],
        ]));
        $this->clean();
        @unlink($this->path(self::STATE));

        return [$state, false];
    }

    /**
     * The downloaded zip, once its hash is still the one recorded when its
     * signatures were verified.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws UpdateFailedException
     */
    protected function verified(array $state): ReleaseArchive
    {
        $archive = $this->path(AvailableRelease::archiveName($state['version']));

        if (! is_file($archive) || ! hash_equals((string) $state['hash'], (string) hash_file('sha256', $archive))) {
            throw new UpdateFailedException('The downloaded release changed after its signature was verified.');
        }

        return new ReleaseArchive($archive);
    }

    /**
     * Record a failure and delete the downloads.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function fail(array $state, UpdateFailedException $e): array
    {
        $state['phase'] = self::FAILED;
        $state['running_since'] = null;
        $state['error'] = ['message' => $e->getMessage(), 'replace' => $e->replace];

        $this->clean();
        $this->save($state);

        return $state;
    }

    /**
     * Run a callback under the update lock, or the fallback when another
     * request holds it.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @param  callable(): TResult  $busy
     * @return TResult
     *
     * @throws UpdateFailedException when the lock file cannot be created
     */
    protected function exclusively(callable $callback, callable $busy): mixed
    {
        if (! is_dir($this->workspace) && ! @mkdir($this->workspace, 0o775, true) && ! is_dir($this->workspace)) {
            throw new UpdateFailedException('The web server cannot write :path.', ['path' => $this->workspace]);
        }

        $lock = @fopen($this->path(self::LOCK), 'c');

        if ($lock === false) {
            throw new UpdateFailedException('The web server cannot write :path.', ['path' => $this->path(self::LOCK)]);
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return $busy();
        }

        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Whether a state is an update under way.
     *
     * @param  array<string, mixed>|null  $state
     *
     * @phpstan-assert-if-true array<string, mixed> $state
     */
    protected function running(?array $state): bool
    {
        return $state !== null && in_array($state['phase'], self::RUNNING, true);
    }

    /**
     * Seconds of work of one step.
     */
    protected function budget(): int
    {
        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? min($this->stepSeconds, intdiv($limit, 3)) : $this->stepSeconds;
    }

    /**
     * Size of the next range, larger when the last one came fast, smaller
     * when it took more than half a step.
     */
    protected function nextChunk(int $chunk, float $seconds): int
    {
        $budget = max(1, $this->budget());

        return match (true) {
            $seconds < $budget / 4 => min($chunk * 2, self::CHUNK_MAX),
            $seconds > $budget / 2 => max(intdiv($chunk, 2), self::CHUNK_MIN),
            default => $chunk,
        };
    }

    /**
     * Refuse to go on when the disk holding the site lacks the space.
     *
     * @throws UpdateFailedException
     */
    protected function ensureSpace(int $bytes): void
    {
        $free = $this->freeSpace();
        $needed = $bytes + self::MARGIN;

        if ($free !== null && $free < $needed) {
            throw new UpdateFailedException('The update needs :needed of free disk space, and :free is left.', [
                'needed' => $this->megabytes($needed),
                'free' => $this->megabytes($free),
            ]);
        }
    }

    /**
     * Free bytes on the disk of the site, null when PHP cannot tell.
     */
    protected function freeSpace(): ?float
    {
        if (! function_exists('disk_free_space')) {
            return null;
        }

        $free = @disk_free_space($this->root ?? $this->workspace);

        return is_float($free) ? $free : null;
    }

    /**
     * Whether PHP can write every folder the update writes to: the site
     * root, releases/, public/ and the folders under public/.
     */
    protected function writable(): bool
    {
        $root = (string) $this->root;

        foreach ([$root, "{$root}/releases", "{$root}/public"] as $folder) {
            if (($folder === $root || is_dir($folder)) && ! is_writable($folder)) {
                return false;
            }
        }

        if (! is_dir("{$root}/public")) {
            return true;
        }

        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator("{$root}/public", FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($entries as $entry) {
                if ($entry->isDir() && ! $entry->isWritable()) {
                    return false;
                }
            }
        } catch (UnexpectedValueException) {
            return false;
        }

        return true;
    }

    /**
     * Whether the zip extension is loaded.
     */
    protected function zipAvailable(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * Whether PHP can open HTTPS connections: OpenSSL, with curl built
     * with TLS or with stream wrappers allowed to open URLs.
     */
    protected function httpsAvailable(): bool
    {
        if (! extension_loaded('openssl')) {
            return false;
        }

        if (function_exists('curl_version')) {
            $curl = curl_version();

            if (is_array($curl) && ($curl['features'] & CURL_VERSION_SSL) !== 0) {
                return true;
            }
        }

        return filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL);
    }

    /**
     * Delete the downloads and the staging file, keeping the state, the
     * lock and the record of the last update.
     */
    protected function clean(): void
    {
        foreach (glob($this->workspace . '/*') ?: [] as $file) {
            if (is_file($file) && ! in_array(basename($file), [self::STATE, self::LOCK, self::LAST], true)) {
                @unlink($file);
            }
        }
    }

    /**
     * Record the state through a rename, so a reader never sees half of it.
     *
     * @param  array<string, mixed>  $state
     */
    protected function save(array &$state): void
    {
        $state['updated_at'] = time();

        $this->put($this->path(self::STATE), (string) json_encode($state, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Write a whole file through a temporary name next to it.
     *
     * @throws UpdateFailedException
     */
    protected function put(string $file, string $contents): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.part';

        if (@file_put_contents($temporary, $contents) !== strlen($contents) || ! @rename($temporary, $file)) {
            @unlink($temporary);

            throw new UpdateFailedException('The web server cannot write :path. The disk may be full.', ['path' => $file]);
        }
    }

    /**
     * Append bytes to a file.
     *
     * @throws UpdateFailedException
     */
    protected function append(string $file, string $bytes): void
    {
        if (@file_put_contents($file, $bytes, FILE_APPEND) !== strlen($bytes)) {
            throw new UpdateFailedException('The web server cannot write :path. The disk may be full.', ['path' => $file]);
        }
    }

    /**
     * Decoded contents of a JSON file of the workspace.
     *
     * @return array<string, mixed>|null
     */
    protected function readJson(string $name): ?array
    {
        $contents = @file_get_contents($this->path($name));
        $data = $contents === false ? null : json_decode($contents, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Absolute path of a file of the workspace.
     */
    protected function path(string $name): string
    {
        return $this->workspace . '/' . $name;
    }

    /**
     * A byte count for a message.
     */
    protected function megabytes(float|int $bytes): string
    {
        return number_format($bytes / 1_000_000, 0, '.', '') . ' MB';
    }
}
