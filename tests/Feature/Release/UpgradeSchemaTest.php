<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Http\Middleware\UpgradeSchema;
use App\Support\Release\SchemaUpgrader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->directory = storage_path('framework/testing/schema-' . Str::random(8));
    mkdir($this->directory);
    $this->state = $this->directory . '/schema-version';

    $this->app->instance(SchemaUpgrader::class, new SchemaUpgrader($this->state, config('app.version'), 200));
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

/**
 * Run a request through the middleware.
 */
function throughUpgradeSchema(): Response
{
    return app(UpgradeSchema::class)->handle(Request::create('/'), fn() => response('next'));
}

/**
 * Undo the cache table migration, leaving it pending.
 */
function rollBackCacheTables(): void
{
    Schema::drop('cache');
    Schema::drop('cache_locks');
    DB::table('migrations')->where('migration', '0001_01_01_000001_create_cache_table')->delete();
}

it('migrates the database before the first request and records the version', function () {
    rollBackCacheTables();

    expect(throughUpgradeSchema()->getContent())->toBe('next')
        ->and(Schema::hasTable('cache_locks'))->toBeTrue()
        ->and(trim((string) file_get_contents($this->state)))->toBe(config('app.version'));
});

it('lets requests through without migrating once the version is recorded', function () {
    file_put_contents($this->state, config('app.version'));
    rollBackCacheTables();

    expect(throughUpgradeSchema()->getContent())->toBe('next')
        ->and(Schema::hasTable('cache_locks'))->toBeFalse();
});

it('answers 503 while another request is migrating', function () {
    $lock = fopen($this->state . '.lock', 'c');
    flock($lock, LOCK_EX);

    try {
        expect(fn() => throughUpgradeSchema())->toThrow(
            fn(HttpException $e) => expect($e->getStatusCode())->toBe(503)
                ->and($e->getHeaders())->toBe(['Retry-After' => (string) UpgradeSchema::RETRY_AFTER]),
        );
    } finally {
        fclose($lock);
    }
});

it('exposes the version of the code', function () {
    expect(config('app.version'))->toBe(trim((string) file_get_contents(base_path('VERSION'))))
        ->and(config('app.version'))->toMatch('/^\d+\.\d+\.\d+/');
});
