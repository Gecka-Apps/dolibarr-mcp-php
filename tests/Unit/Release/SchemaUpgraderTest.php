<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Release\SchemaUpgradeInProgressException;
use App\Support\Release\SchemaUpgrader;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/schema-' . Str::random(8));
    mkdir($this->directory);
    $this->state = $this->directory . '/schema-version';
    $this->runs = 0;
    $this->migrate = function (): void {
        $this->runs++;
    };
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

it('migrates a database that has no recorded version and records it', function () {
    $upgrader = new SchemaUpgrader($this->state, '0.1.0');

    expect($upgrader->upgrade($this->migrate))->toBeTrue()
        ->and($this->runs)->toBe(1)
        ->and($upgrader->recorded())->toBe('0.1.0')
        ->and($upgrader->upToDate())->toBeTrue();
});

it('leaves a database at the version of the code alone', function () {
    file_put_contents($this->state, "0.1.0\n");

    expect((new SchemaUpgrader($this->state, '0.1.0'))->upgrade($this->migrate))->toBeFalse()
        ->and($this->runs)->toBe(0);
});

it('migrates a database recorded at an older version', function () {
    file_put_contents($this->state, "0.1.0\n");
    $upgrader = new SchemaUpgrader($this->state, '0.2.0');

    expect($upgrader->upgrade($this->migrate))->toBeTrue()
        ->and($this->runs)->toBe(1)
        ->and($upgrader->recorded())->toBe('0.2.0');
});

it('leaves a database recorded at a newer version alone', function () {
    file_put_contents($this->state, "0.2.0\n");
    $upgrader = new SchemaUpgrader($this->state, '0.1.0');

    expect($upgrader->upgrade($this->migrate))->toBeFalse()
        ->and($this->runs)->toBe(0)
        ->and($upgrader->recorded())->toBe('0.2.0');
});

it('records nothing when the migration fails', function () {
    $upgrader = new SchemaUpgrader($this->state, '0.1.0');

    expect(fn() => $upgrader->upgrade(fn() => throw new RuntimeException('broken')))
        ->toThrow(RuntimeException::class, 'broken');

    expect($upgrader->recorded())->toBeNull()
        ->and($upgrader->upgrade($this->migrate))->toBeTrue();
});

it('gives up waiting when another request holds the lock', function () {
    $lock = fopen($this->state . '.lock', 'c');
    flock($lock, LOCK_EX);

    try {
        expect(fn() => (new SchemaUpgrader($this->state, '0.1.0', 200))->upgrade($this->migrate))
            ->toThrow(SchemaUpgradeInProgressException::class);
    } finally {
        fclose($lock);
    }

    expect($this->runs)->toBe(0);
});

it('skips the migration that another request completed while it waited', function () {
    // Another process takes the lock, records the version 300 ms later and
    // lets go.
    $code = sprintf(
        '$lock = fopen(%1$s, "c"); flock($lock, LOCK_EX); echo "locked\n"; usleep(300000); file_put_contents(%2$s, "0.1.0\n"); flock($lock, LOCK_UN);',
        var_export($this->state . '.lock', true),
        var_export($this->state, true),
    );
    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);

    expect(fgets($pipes[1]))->toBe("locked\n");

    $upgrader = new SchemaUpgrader($this->state, '0.1.0');

    expect($upgrader->upgrade($this->migrate))->toBeFalse()
        ->and($this->runs)->toBe(0)
        ->and($upgrader->recorded())->toBe('0.1.0');

    fclose($pipes[1]);
    proc_close($process);
});
