<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

/**
 * Verifies the signatures of a release zip with the public keys this
 * release ships.
 *
 * A zip carries one detached signature per algorithm, over its raw bytes.
 * Ed25519 is always required. ML-DSA-87 is required wherever the OpenSSL
 * of the server knows it, from 3.5 on, and left unchecked elsewhere.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ReleaseSignature
{
    public const ED25519 = 'ed25519';

    public const ML_DSA_87 = 'ml-dsa-87';

    /**
     * Algorithms a zip is signed with, in the order they are checked.
     */
    public const ALGORITHMS = [self::ED25519, self::ML_DSA_87];

    /**
     * Create the check with the folder holding one <algorithm>.pem public
     * key per algorithm.
     */
    public function __construct(
        protected string $keys,
    ) {}

    /**
     * Name of the signature file of a zip for an algorithm.
     */
    public static function fileName(string $archive, string $algorithm): string
    {
        return "{$archive}.{$algorithm}.sig";
    }

    /**
     * Algorithms this server can verify.
     *
     * @return list<string>
     */
    public function supported(): array
    {
        return array_values(array_filter(self::ALGORITHMS, fn(string $algorithm): bool => $this->key($algorithm) !== null));
    }

    /**
     * Verify the signatures of a zip.
     *
     * @param  string  $archive  path of the zip
     * @param  array<string, string>  $signatures  raw signature by algorithm
     * @return list<string> the algorithms the zip was verified with
     *
     * @throws InvalidReleaseSignatureException when a signature this server can verify is missing or wrong, or when it cannot verify Ed25519
     */
    public function verify(string $archive, array $signatures): array
    {
        $supported = $this->supported();

        if (! in_array(self::ED25519, $supported, true)) {
            throw new InvalidReleaseSignatureException('This server cannot verify Ed25519 signatures.');
        }

        $contents = @file_get_contents($archive);

        if ($contents === false) {
            throw new InvalidReleaseSignatureException("Cannot read {$archive}.");
        }

        foreach ($supported as $algorithm) {
            $signature = $signatures[$algorithm] ?? '';

            if ($signature === '') {
                throw new InvalidReleaseSignatureException("The {$algorithm} signature is missing.");
            }

            // Both algorithms hash the message themselves, hence no digest.
            if (openssl_verify($contents, $signature, $this->key($algorithm), 0) !== 1) {
                throw new InvalidReleaseSignatureException("The {$algorithm} signature does not match.");
            }
        }

        return $supported;
    }

    /**
     * Public key of an algorithm, null when the key is absent or OpenSSL
     * does not know the algorithm.
     */
    protected function key(string $algorithm): ?\OpenSSLAsymmetricKey
    {
        $pem = @file_get_contents("{$this->keys}/{$algorithm}.pem");

        if ($pem === false) {
            return null;
        }

        $key = openssl_pkey_get_public($pem);

        // A failed load leaves its errors on the OpenSSL queue.
        while (openssl_error_string() !== false);

        return $key === false ? null : $key;
    }
}
