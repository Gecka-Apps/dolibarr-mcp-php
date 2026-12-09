<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Release\InvalidReleaseSignatureException;
use App\Support\Release\ReleaseSignature;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/signature-' . Str::random(8));
    $this->keys = $this->directory . '/keys';
    File::ensureDirectoryExists($this->keys);

    $this->archive = $this->directory . '/release.zip';
    file_put_contents($this->archive, random_bytes(4096));

    // Creates the key pair of an algorithm with the openssl command, writes
    // its public half where the check reads it and signs the archive.
    $this->sign = function (string $algorithm): string {
        $private = "{$this->directory}/{$algorithm}.pem";
        $signature = "{$this->directory}/{$algorithm}.sig";

        Process::run(['openssl', 'genpkey', '-algorithm', strtoupper($algorithm), '-out', $private])->throw();
        Process::run(['openssl', 'pkey', '-in', $private, '-pubout', '-out', "{$this->keys}/{$algorithm}.pem"])->throw();
        Process::run(['openssl', 'pkeyutl', '-sign', '-inkey', $private, '-rawin', '-in', $this->archive, '-out', $signature])->throw();

        return file_get_contents($signature);
    };

    $this->check = new ReleaseSignature($this->keys);
    $this->quantumSafe = OPENSSL_VERSION_NUMBER >= 0x30500000;
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

it('names the signature file of a zip', function () {
    expect(ReleaseSignature::fileName('dolibarr-mcp-1.2.3.zip', ReleaseSignature::ML_DSA_87))
        ->toBe('dolibarr-mcp-1.2.3.zip.ml-dsa-87.sig');
});

it('verifies a zip signed with both algorithms', function () {
    $signatures = [
        ReleaseSignature::ED25519 => ($this->sign)(ReleaseSignature::ED25519),
        ReleaseSignature::ML_DSA_87 => ($this->sign)(ReleaseSignature::ML_DSA_87),
    ];

    expect($this->check->verify($this->archive, $signatures))->toBe(ReleaseSignature::ALGORITHMS);
})->skip(fn() => ! $this->quantumSafe, 'OpenSSL 3.5 or later is required.');

it('verifies with Ed25519 alone where OpenSSL does not know ML-DSA-87', function () {
    $signatures = [ReleaseSignature::ED25519 => ($this->sign)(ReleaseSignature::ED25519)];

    // An unreadable key is what an older OpenSSL makes of an ML-DSA-87 one.
    file_put_contents($this->keys . '/ml-dsa-87.pem', "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n");

    expect($this->check->supported())->toBe([ReleaseSignature::ED25519])
        ->and($this->check->verify($this->archive, $signatures))->toBe([ReleaseSignature::ED25519]);
});

it('refuses a zip changed after it was signed', function () {
    $signatures = [
        ReleaseSignature::ED25519 => ($this->sign)(ReleaseSignature::ED25519),
        ReleaseSignature::ML_DSA_87 => ($this->sign)(ReleaseSignature::ML_DSA_87),
    ];

    file_put_contents($this->archive, 'x', FILE_APPEND);

    expect(fn() => $this->check->verify($this->archive, $signatures))
        ->toThrow(InvalidReleaseSignatureException::class, 'The ed25519 signature does not match.');
})->skip(fn() => ! $this->quantumSafe, 'OpenSSL 3.5 or later is required.');

it('refuses a zip whose signature for one algorithm is wrong or missing', function (string $algorithm, ?string $signature, string $message) {
    $signatures = [
        ReleaseSignature::ED25519 => ($this->sign)(ReleaseSignature::ED25519),
        ReleaseSignature::ML_DSA_87 => ($this->sign)(ReleaseSignature::ML_DSA_87),
    ];

    if ($signature === null) {
        unset($signatures[$algorithm]);
    } else {
        $signatures[$algorithm] = $signature;
    }

    expect(fn() => $this->check->verify($this->archive, $signatures))
        ->toThrow(InvalidReleaseSignatureException::class, $message);
})->with([
    'Ed25519 missing' => [ReleaseSignature::ED25519, null, 'The ed25519 signature is missing.'],
    'Ed25519 wrong' => [ReleaseSignature::ED25519, str_repeat("\0", 64), 'The ed25519 signature does not match.'],
    'ML-DSA-87 missing' => [ReleaseSignature::ML_DSA_87, null, 'The ml-dsa-87 signature is missing.'],
    'ML-DSA-87 wrong' => [ReleaseSignature::ML_DSA_87, str_repeat("\0", 4627), 'The ml-dsa-87 signature does not match.'],
])->skip(fn() => ! $this->quantumSafe, 'OpenSSL 3.5 or later is required.');

it('refuses a zip signed with another key', function () {
    $signatures = [ReleaseSignature::ED25519 => ($this->sign)(ReleaseSignature::ED25519)];
    ($this->sign)(ReleaseSignature::ED25519);
    File::delete($this->keys . '/ml-dsa-87.pem');

    expect(fn() => $this->check->verify($this->archive, $signatures))
        ->toThrow(InvalidReleaseSignatureException::class, 'The ed25519 signature does not match.');
});

it('refuses every zip without the Ed25519 public key', function () {
    expect(fn() => $this->check->verify($this->archive, []))
        ->toThrow(InvalidReleaseSignatureException::class, 'This server cannot verify Ed25519 signatures.');
});
