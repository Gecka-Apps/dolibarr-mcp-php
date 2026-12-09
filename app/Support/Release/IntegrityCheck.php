<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

/**
 * Compares the files of an extracted release with the checksums shipped in
 * it, to tell a damaged or incomplete extraction apart before any of those
 * files runs.
 *
 * The checksums file sits in the release folder. Its first line holds the
 * number of entries, then each line reads "<sha256>\t<size>\t<path>", the
 * path being relative to the site root.
 *
 * Runs before Composer's autoloader, which may be among the damaged files,
 * so it only relies on plain PHP and is required by path.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class IntegrityCheck
{
    /**
     * Checksums file, relative to the release folder.
     */
    public const CHECKSUMS = 'checksums.txt';

    /**
     * A listed file that does not exist.
     */
    public const MISSING = 'missing';

    /**
     * A listed file whose size or contents differ from the shipped ones.
     */
    public const DAMAGED = 'damaged';

    /**
     * Create the check of a release extracted under a site root.
     */
    public function __construct(
        protected string $root,
        protected string $version,
    ) {}

    /**
     * Whether a previous request recorded a successful check of this
     * release. One stat call.
     */
    public function passed(): bool
    {
        return is_file($this->path($this->recordPath()));
    }

    /**
     * Record a successful check. Needs storage/framework, which the
     * provisioner creates; when it cannot be written to, nothing is recorded
     * and the next request checks again.
     */
    public function record(): void
    {
        @touch($this->path($this->recordPath()));
    }

    /**
     * Files that differ from the checksums, as paths relative to the site
     * root mapped to MISSING or DAMAGED. A missing or unreadable checksums
     * file is reported under its own path.
     *
     * Sizes are compared first and contents are only hashed once every size
     * matches, so the list holds the size problems alone when there are any.
     *
     * @return array<string, self::MISSING|self::DAMAGED>
     */
    public function problems(): array
    {
        clearstatcache();

        $checksums = $this->checksums();

        if ($checksums === null) {
            return [$this->checksumsPath() => is_file($this->path($this->checksumsPath())) ? self::DAMAGED : self::MISSING];
        }

        $problems = [];

        foreach ($checksums as $path => [$size]) {
            if (! is_file($this->path($path))) {
                $problems[$path] = self::MISSING;
            } elseif (filesize($this->path($path)) !== $size) {
                $problems[$path] = self::DAMAGED;
            }
        }

        if ($problems !== []) {
            return $problems;
        }

        foreach ($checksums as $path => [, $hash]) {
            if (@hash_file('sha256', $this->path($path)) !== $hash) {
                $problems[$path] = self::DAMAGED;
            }
        }

        return $problems;
    }

    /**
     * Checksums file of the release, relative to the site root.
     */
    public function checksumsPath(): string
    {
        return 'releases/' . $this->version . '/' . self::CHECKSUMS;
    }

    /**
     * Entries of the checksums file keyed by path, or null when the file is
     * missing, truncated or malformed.
     *
     * @return array<string, array{int, string}>|null
     */
    protected function checksums(): ?array
    {
        $contents = @file_get_contents($this->path($this->checksumsPath()));

        if ($contents === false || ! str_ends_with($contents, "\n")) {
            return null;
        }

        $lines = explode("\n", substr($contents, 0, -1));
        $count = array_shift($lines);

        if (! ctype_digit($count) || (int) $count !== count($lines)) {
            return null;
        }

        $checksums = [];

        foreach ($lines as $line) {
            if (preg_match('/^([0-9a-f]{64})\t(\d+)\t(.+)$/', $line, $match) !== 1) {
                return null;
            }

            $checksums[$match[3]] = [(int) $match[2], $match[1]];
        }

        return $checksums;
    }

    /**
     * File recording a successful check, relative to the site root.
     */
    protected function recordPath(): string
    {
        return 'storage/framework/verified-' . $this->version;
    }

    /**
     * Absolute path of a file relative to the site root.
     */
    protected function path(string $relative): string
    {
        return $this->root . '/' . $relative;
    }
}
