<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Release\Provisioner;
use App\Support\Release\SiteNotWritableException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = storage_path('framework/testing/site-' . Str::random(8));
    mkdir($this->root);
});

afterEach(function () {
    chmod($this->root, 0755);
    File::deleteDirectory($this->root);
});

it('creates the .env file, the storage folders and the database', function () {
    $provisioner = new Provisioner($this->root);

    expect($provisioner->provisioned())->toBeFalse();

    $provisioner->provision();

    expect($provisioner->provisioned())->toBeTrue();

    foreach (Provisioner::DIRECTORIES as $directory) {
        expect($this->root . '/' . $directory)->toBeDirectory();
    }

    expect(filesize($this->root . '/storage/database.sqlite'))->toBe(0)
        ->and(fileperms($this->root . '/.env') & 0777)->toBe(0600)
        ->and(glob($this->root . '/{,storage/}.*.tmp', GLOB_BRACE))->toBe([]);
});

it('writes a production environment with a valid application key', function () {
    (new Provisioner($this->root))->provision();

    $environment = Dotenv\Dotenv::parse((string) file_get_contents($this->root . '/.env'));

    expect($environment)->toMatchArray([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_URL' => '',
        'LOG_LEVEL' => 'warning',
        'DB_CONNECTION' => 'sqlite',
        'SESSION_DRIVER' => 'database',
        'CACHE_STORE' => 'database',
    ])
        ->and($environment['APP_KEY'])->toStartWith('base64:')
        ->and(strlen((string) base64_decode(substr($environment['APP_KEY'], 7), true)))->toBe(32);
});

it('never replaces an existing .env file or database', function () {
    $provisioner = new Provisioner($this->root);
    $provisioner->provision();

    file_put_contents($this->root . '/storage/database.sqlite', 'data');
    $environment = file_get_contents($this->root . '/.env');
    unlink($this->root . '/storage/database.sqlite');
    File::deleteDirectory($this->root . '/storage/framework/views');

    $provisioner->provision();

    expect(file_get_contents($this->root . '/.env'))->toBe($environment)
        ->and($this->root . '/storage/framework/views')->toBeDirectory()
        ->and($this->root . '/storage/database.sqlite')->toBeFile();
});

it('gives every concurrent first request the same .env file', function () {
    $code = sprintf(
        'require %s; (new %s(%s))->provision(); echo file_get_contents(%s);',
        var_export(base_path('vendor/autoload.php'), true),
        Provisioner::class,
        var_export($this->root, true),
        var_export($this->root . '/.env', true),
    );

    $processes = [];

    foreach (range(1, 8) as $i) {
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    $outputs = [];

    foreach ($processes as [$process, $pipes]) {
        $outputs[] = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        expect(proc_close($process))->toBe(0, $errors);
    }

    expect(array_unique($outputs))->toBe([file_get_contents($this->root . '/.env')]);
});

it('names the site folder when it cannot be written to', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('Permissions do not apply to root.');
    }

    chmod($this->root, 0555);

    expect(fn() => (new Provisioner($this->root))->provision())
        ->toThrow(fn(SiteNotWritableException $e) => expect($e->path)->toBe('')
            ->and($e->getMessage())->toContain('the one that contains current.php'));
});

it('names the storage folder when it cannot be written to', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('Permissions do not apply to root.');
    }

    mkdir($this->root . '/storage', 0555);

    try {
        expect(fn() => (new Provisioner($this->root))->provision())
            ->toThrow(fn(SiteNotWritableException $e) => expect($e->path)->toBe('storage'));
    } finally {
        chmod($this->root . '/storage', 0755);
    }
});
