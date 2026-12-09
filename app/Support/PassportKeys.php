<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use phpseclib4\Crypt\RSA;
use RuntimeException;

/**
 * The RSA key pair Passport signs access tokens with.
 *
 * Generated from PHP rather than with passport:keys, so a server hosted
 * without a shell can still be installed. Keys given through the
 * PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY variables take precedence
 * over files.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class PassportKeys
{
    /**
     * Same length as passport:keys.
     */
    public const BITS = 4096;

    /**
     * Create the key manager.
     */
    public function __construct(protected Config $config) {}

    /**
     * Whether both keys are available, from the environment or as files.
     */
    public function exist(): bool
    {
        if (filled($this->config->get('passport.private_key')) && filled($this->config->get('passport.public_key'))) {
            return true;
        }

        return is_file($this->privateKeyPath()) && is_file($this->publicKeyPath());
    }

    /**
     * Generate the pair unless it already exists. A lone half is replaced,
     * since neither key works without the other.
     *
     * @throws RuntimeException when a key file cannot be written
     */
    public function ensure(): void
    {
        if ($this->exist()) {
            return;
        }

        $key = RSA::createKey(self::BITS);

        // The permissions are those league/oauth2-server accepts for key files.
        $this->write($this->publicKeyPath(), (string) $key->getPublicKey(), 0660);
        $this->write($this->privateKeyPath(), (string) $key, 0600);
    }

    /**
     * Location of the private key file.
     */
    public function privateKeyPath(): string
    {
        return Passport::keyPath('oauth-private.key');
    }

    /**
     * Location of the public key file.
     */
    public function publicKeyPath(): string
    {
        return Passport::keyPath('oauth-public.key');
    }

    /**
     * Write a key through a temporary file that has its final permissions
     * before any content reaches it, then move it into place.
     *
     * The temporary name keeps the .key extension so an interrupted write
     * stays covered by the same ignore rules as the keys.
     */
    protected function write(string $path, string $contents, int $mode): void
    {
        $temporary = dirname($path) . '/.' . basename($path, '.key') . '-' . Str::random(8) . '.key';

        $handle = @fopen($temporary, 'x');

        if ($handle === false) {
            throw new RuntimeException("Cannot create the Passport key file {$path}.");
        }

        chmod($temporary, $mode);
        $written = fwrite($handle, $contents);
        fclose($handle);

        if ($written !== strlen($contents) || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("Cannot write the Passport key file {$path}.");
        }
    }
}
