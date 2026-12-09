<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support;

use RuntimeException;
use SensitiveParameter;

/**
 * The code that proves the person installing the server has access to its
 * files. It lives in storage/install-code.txt, never leaves the server over
 * HTTP, and is deleted once the installation succeeds.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class InstallCode
{
    /**
     * File name under the storage folder.
     */
    public const FILE = 'install-code.txt';

    /**
     * Characters of a code, without the ones that read alike (0/O, 1/I/L).
     */
    protected const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * Location of the code file.
     */
    protected string $path;

    /**
     * Create the code manager. The default location is the storage folder,
     * which is the site root's storage/ in a deployed release.
     */
    public function __construct(?string $path = null)
    {
        $this->path = $path ?? storage_path(self::FILE);
    }

    /**
     * Location of the code file.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Create the code file unless it exists.
     *
     * The file gets its permissions before any content reaches it, and
     * appears complete through a hard link, which never replaces a file:
     * of two racing requests, the first code stays.
     *
     * @throws RuntimeException when the file cannot be written
     */
    public function ensure(): void
    {
        if (is_file($this->path)) {
            return;
        }

        $contents = $this->generate() . "\n";
        $temporary = dirname($this->path) . '/.' . basename($this->path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temporary, 'x');

        if ($handle === false) {
            throw new RuntimeException("Cannot create the installation code file {$this->path}.");
        }

        chmod($temporary, 0600);
        $written = fwrite($handle, $contents);
        fclose($handle);

        // Some hosts forbid hard links: a rename still never exposes a
        // partial file.
        if ($written === strlen($contents) && ! @link($temporary, $this->path) && ! is_file($this->path)) {
            @rename($temporary, $this->path);
        }

        @unlink($temporary);
        clearstatcache(true, $this->path);

        if (! is_file($this->path)) {
            throw new RuntimeException("Cannot write the installation code file {$this->path}.");
        }
    }

    /**
     * Whether the given code is the one in the file. Case, spaces and
     * dashes are ignored, and the comparison takes constant time.
     */
    public function matches(#[SensitiveParameter] string $given): bool
    {
        $contents = is_file($this->path) ? @file_get_contents($this->path) : false;

        if ($contents === false) {
            return false;
        }

        $expected = $this->normalise($contents);

        return $expected !== '' && hash_equals($expected, $this->normalise($given));
    }

    /**
     * Delete the code file.
     */
    public function forget(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /**
     * A new code: four groups of four characters, about 79 bits of
     * randomness.
     */
    protected function generate(): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $characters = '';

        for ($i = 0; $i < 16; $i++) {
            $characters .= self::ALPHABET[random_int(0, $last)];
        }

        return implode('-', str_split($characters, 4));
    }

    /**
     * A code reduced to its significant characters, upper case.
     */
    protected function normalise(#[SensitiveParameter] string $code): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', $code));
    }
}
