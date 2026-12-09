<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\PassportKeys;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use League\OAuth2\Server\ResourceServer;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->keyDirectory = storage_path('framework/testing/passport-' . Str::random(8));
    File::ensureDirectoryExists($this->keyDirectory);
    Passport::loadKeysFrom($this->keyDirectory);

    config(['passport.private_key' => null, 'passport.public_key' => null]);
});

afterEach(function () {
    Passport::$keyPath = null;
    File::deleteDirectory($this->keyDirectory);
});

it('generates the signing keys during installation', function () {
    $this->expectResolve('admin-key', 'https://erp.example.com/api/index.php', $this->identity());
    $code = $this->useInstallCode();
    $code->ensure();

    $this->postJson('/api/install', ['install_code' => $this->installCodeOf($code), 'dolibarr_url' => 'https://erp.example.com', 'timezone' => 'Pacific/Noumea', 'api_key' => 'admin-key'])
        ->assertCreated();

    $private = "{$this->keyDirectory}/oauth-private.key";
    $public = "{$this->keyDirectory}/oauth-public.key";

    expect(File::get($private))->toContain('PRIVATE KEY')
        ->and(File::get($public))->toContain('PUBLIC KEY')
        ->and(fileperms($private) & 0777)->toBe(0600)
        ->and(fileperms($public) & 0777)->toBe(0660)
        ->and(File::files($this->keyDirectory))->toHaveCount(2);

    openssl_sign('payload', $signature, File::get($private), OPENSSL_ALGO_SHA256);
    expect(openssl_verify('payload', $signature, File::get($public), OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(openssl_pkey_get_details(openssl_pkey_get_private(File::get($private)))['bits'])->toBe(PassportKeys::BITS)
        ->and(app(ResourceServer::class))->toBeInstanceOf(ResourceServer::class);
});

it('keeps keys that already exist', function () {
    File::put("{$this->keyDirectory}/oauth-private.key", 'existing private');
    File::put("{$this->keyDirectory}/oauth-public.key", 'existing public');

    app(PassportKeys::class)->ensure();

    expect(File::get("{$this->keyDirectory}/oauth-private.key"))->toBe('existing private');
});

it('replaces a key left without its counterpart', function () {
    File::put("{$this->keyDirectory}/oauth-public.key", 'orphan public');

    app(PassportKeys::class)->ensure();

    expect(File::get("{$this->keyDirectory}/oauth-public.key"))->toContain('PUBLIC KEY')
        ->and(File::exists("{$this->keyDirectory}/oauth-private.key"))->toBeTrue();
});

it('writes nothing when the keys come from the environment', function () {
    config(['passport.private_key' => 'env private', 'passport.public_key' => 'env public']);

    app(PassportKeys::class)->ensure();

    expect(File::files($this->keyDirectory))->toBe([]);
});
