<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Models\User;
use App\Support\Release\ReleaseSignature;
use App\Support\Release\ReleaseSource;
use App\Support\Release\Updater;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;
use Tests\Support\ReleaseFactory;

uses(InteractsWithDolibarr::class);

const UPDATE_TEST_ZIP_URL = 'https://downloads.test/v1.1.0/dolibarr-mcp-1.1.0.zip';

/**
 * An updater of the test site whose probes of the environment answer as
 * the overrides say.
 *
 * @param  array{zip?: bool, https?: bool, free?: float}  $overrides
 */
function updateTestUpdater(?string $root, string $workspace, array $overrides): Updater
{
    return new class ($root, $workspace, '1.0.0', app(ReleaseSignature::class), app(ReleaseSource::class), 0, $overrides) extends Updater {
        /**
         * @param  array{zip?: bool, https?: bool, free?: float}  $overrides
         */
        public function __construct(?string $root, string $workspace, string $installed, ReleaseSignature $signature, ReleaseSource $source, int $stepSeconds, protected array $overrides)
        {
            parent::__construct($root, $workspace, $installed, $signature, $source, $stepSeconds);
        }

        protected function zipAvailable(): bool
        {
            return $this->overrides['zip'] ?? parent::zipAvailable();
        }

        protected function httpsAvailable(): bool
        {
            return $this->overrides['https'] ?? parent::httpsAvailable();
        }

        protected function freeSpace(): ?float
        {
            return $this->overrides['free'] ?? parent::freeSpace();
        }
    };
}

beforeEach(function () {
    $this->installServer();
    $this->admin = User::factory()->admin()->create(['api_key' => 'admin-key']);

    config(['updates.api_url' => 'https://api.github.test', 'updates.repository' => 'Gecka-Apps/dolibarr-mcp-php']);

    $this->factory = new ReleaseFactory(storage_path('framework/testing/update-' . Str::random(8)));
    $this->root = $this->factory->site('site', '1.0.0');
    $this->workspace = $this->root . '/storage/app/update';
    $this->algorithms = $this->factory->keyPairs();
    $this->app->instance(ReleaseSignature::class, new ReleaseSignature($this->factory->keys));

    // One entry, one range or one phase per step.
    $this->useUpdater = function (?string $root, array $overrides = []): void {
        $this->app->instance(Updater::class, updateTestUpdater($root, $this->workspace, $overrides));
    };
    ($this->useUpdater)($this->root);

    // Files of the fake download host by URL, and the answer of the API.
    $this->files = [];
    $this->honourRange = true;
    $this->latest = fn() => Http::response(['message' => 'Not Found'], 404);

    Http::fake(function (Request $request) {
        if ($request->url() === 'https://api.github.test/repos/Gecka-Apps/dolibarr-mcp-php/releases/latest') {
            return ($this->latest)();
        }

        $file = $this->files[$request->url()] ?? null;

        if ($file === null) {
            return Http::response('Not Found', 404);
        }

        if ($this->honourRange && preg_match('/^bytes=(\d+)-(\d+)$/', $request->header('Range')[0] ?? '', $range) === 1) {
            $to = min((int) $range[2], strlen($file) - 1);

            return Http::response(substr($file, (int) $range[1], $to - (int) $range[1] + 1), 206, [
                'Content-Range' => "bytes {$range[1]}-{$to}/" . strlen($file),
            ]);
        }

        return Http::response($file);
    });

    // Publish a zip of a version, signed with the given algorithms, and
    // announce it under that version or another one.
    $this->publish = function (string $version, ?array $entries = null, ?array $signWith = null, ?string $announce = null, array $links = []): string {
        $announce ??= $version;
        $name = "dolibarr-mcp-{$announce}.zip";
        $archive = $this->factory->zip($name, $entries ?? ReleaseFactory::entries($version), $links);
        $base = "https://downloads.test/v{$announce}";
        $assets = [['name' => $name, 'browser_download_url' => "{$base}/{$name}", 'size' => filesize($archive)]];
        $this->files["{$base}/{$name}"] = file_get_contents($archive);

        foreach ($signWith ?? $this->algorithms as $algorithm) {
            $signature = $this->factory->sign($archive, $algorithm);
            $assets[] = ['name' => "{$name}.{$algorithm}.sig", 'browser_download_url' => "{$base}/{$name}.{$algorithm}.sig", 'size' => strlen($signature)];
            $this->files["{$base}/{$name}.{$algorithm}.sig"] = $signature;
        }

        $this->latest = fn() => Http::response([
            'tag_name' => "v{$announce}",
            'html_url' => "https://github.test/Gecka-Apps/dolibarr-mcp-php/releases/tag/v{$announce}",
            'published_at' => '2026-12-01T10:00:00Z',
            'draft' => false,
            'prerelease' => false,
            'assets' => $assets,
        ]);

        return $archive;
    };

    // Start the update, then step until it is over.
    $this->runUpdate = function (): TestResponse {
        $response = $this->postJson('/api/update')->assertOk();

        for ($i = 0; $i < 500 && in_array($response->json('data.update.phase'), Updater::RUNNING, true); $i++) {
            $response = $this->postJson('/api/update/step')->assertOk();
        }

        return $response;
    };

    // The site as extracting the zip by hand over a fresh copy leaves it.
    $this->plainExtraction = function (string $archive): array {
        $plain = $this->factory->site('plain', '1.0.0');
        $zip = new ZipArchive();
        $zip->open($archive);
        $zip->extractTo($plain);
        $zip->close();

        return ReleaseFactory::tree($plain, ['storage']);
    };

    $this->site = fn(): array => ReleaseFactory::tree($this->root, ['storage']);
    $this->before = ($this->site)();
    $this->downloads = fn(): int => collect(Http::recorded())->filter(fn(array $pair): bool => str_starts_with($pair[0]->url(), 'https://downloads.test/'))->count();

    $this->signIn($this->admin);
});

afterEach(function () {
    @chmod($this->root, 0o775);
    File::deleteDirectory($this->factory->directory);
});

it('reports the installed version and the latest release', function () {
    ($this->publish)('1.1.0');

    $this->getJson('/api/update')
        ->assertOk()
        ->assertJsonPath('data.installed', '1.0.0')
        ->assertJsonPath('data.latest', [
            'version' => '1.1.0',
            'notes_url' => 'https://github.test/Gecka-Apps/dolibarr-mcp-php/releases/tag/v1.1.0',
            'published_at' => '2026-12-01T10:00:00Z',
        ])
        ->assertJsonPath('data.check_error', null)
        ->assertJsonPath('data.update_available', true)
        ->assertJsonPath('data.blockers', [])
        ->assertJsonPath('data.verifiable_with', $this->algorithms)
        ->assertJsonPath('data.update', null)
        ->assertJsonPath('data.last_update', null);
});

it('sends nothing but a User-Agent naming the software and its version', function () {
    ($this->publish)('1.1.0');

    ($this->runUpdate)()->assertJsonPath('data.update.phase', Updater::DONE);

    expect(Http::recorded())->not->toBeEmpty();

    foreach (Http::recorded() as [$request]) {
        expect($request->header('User-Agent'))->toBe(['Dolibarr-MCP/' . config('app.version')])
            ->and(array_diff(array_map(strtolower(...), array_keys($request->headers())), ['user-agent', 'accept', 'range', 'host']))->toBe([]);
    }
});

it('keeps the lookup in the cache until a check is asked for', function () {
    ($this->publish)('1.1.0');

    $this->getJson('/api/update')->assertOk();
    $this->getJson('/api/update')->assertOk();
    Http::assertSentCount(1);

    $this->postJson('/api/update/check')->assertOk()->assertJsonPath('data.latest.version', '1.1.0');
    Http::assertSentCount(2);
});

it('reports a failed lookup without failing the page', function (Closure $answer, string $reason) {
    $this->latest = $answer;

    $this->getJson('/api/update')
        ->assertOk()
        ->assertJsonPath('data.installed', '1.0.0')
        ->assertJsonPath('data.latest', null)
        ->assertJsonPath('data.check_error', $reason)
        ->assertJsonPath('data.update_available', false);
})->with([
    'rate limit' => [fn() => fn() => Http::response(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0']), 'rate_limited'],
    'too many requests' => [fn() => fn() => Http::response('', 429), 'rate_limited'],
    'network' => [fn() => fn() => Http::failedConnection('Could not resolve host'), 'unreachable'],
    'server error' => [fn() => fn() => Http::response('', 502), 'unreachable'],
    'no release yet' => [fn() => fn() => Http::response(['message' => 'Not Found'], 404), 'no_release'],
    'not a release' => [fn() => fn() => Http::response(['tag_name' => 'nightly']), 'invalid'],
    'forbidden' => [fn() => fn() => Http::response('', 403), 'invalid'],
]);

it('keeps offering the release last read while the source is rate limited', function () {
    ($this->publish)('1.1.0');
    $this->getJson('/api/update')->assertOk();

    $this->latest = fn() => Http::response('', 429);

    $this->postJson('/api/update/check')
        ->assertOk()
        ->assertJsonPath('data.check_error', 'rate_limited')
        ->assertJsonPath('data.latest.version', '1.1.0')
        ->assertJsonPath('data.update_available', true);
});

it('updates the site as extracting the zip over it by hand does', function () {
    $archive = ($this->publish)('1.1.0');

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::DONE)
        ->assertJsonPath('data.update.version', '1.1.0')
        ->assertJsonPath('data.update.verified_by', $this->algorithms);

    expect(($this->site)())->toBe(($this->plainExtraction)($archive))
        ->and(file_get_contents($this->root . '/current.php'))->toBe("<?php return '1.1.0';\n")
        ->and(file_get_contents($this->root . '/.env'))->toBe("APP_KEY=base64:site-secret\n")
        ->and(file_get_contents($this->root . '/storage/database.sqlite'))->toBe('data of the site')
        ->and(array_map(basename(...), glob($this->workspace . '/*')))->toBe(['last.json', 'update.lock'])
        ->and(json_decode(file_get_contents($this->workspace . '/last.json'), true))->toMatchArray([
            'version' => '1.1.0',
            'from' => '1.0.0',
            'verified_by' => $this->algorithms,
        ]);
});

it('writes current.php only once every other file is in place', function () {
    ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();
    $phases = [];

    do {
        $phase = $this->postJson('/api/update/step')->assertOk()->json('data.update.phase');
        $phases[] = $phase;

        if ($phase !== Updater::DONE) {
            expect(file_get_contents($this->root . '/current.php'))->toBe("<?php return '1.0.0';\n");
        }
    } while (in_array($phase, Updater::RUNNING, true));

    expect(array_values(array_unique($phases)))->toBe([Updater::VERIFY, Updater::EXTRACT, Updater::SWITCH, Updater::DONE]);
});

it('downloads the zip in ranges, or whole from a server that ignores them', function (bool $honourRange) {
    $this->honourRange = $honourRange;
    $archive = ($this->publish)('1.1.0', [...ReleaseFactory::entries('1.1.0'), 'public/build/assets/blob.bin' => random_bytes(3_500_000)]);

    ($this->runUpdate)()->assertJsonPath('data.update.phase', Updater::DONE);

    $ranges = collect(Http::recorded())->filter(fn(array $pair): bool => $pair[0]->hasHeader('Range'))->count();

    expect($honourRange ? $ranges > 1 : $ranges === 1)->toBeTrue()
        ->and(($this->site)())->toBe(($this->plainExtraction)($archive));
})->with(['ranges' => true, 'whole' => false]);

it('shows the record of the update once the new release runs', function () {
    ($this->publish)('1.1.0');
    ($this->runUpdate)();

    $this->app->instance(Updater::class, new Updater($this->root, $this->workspace, '1.1.0', app(ReleaseSignature::class), app(ReleaseSource::class), 0));

    $this->getJson('/api/update')
        ->assertOk()
        ->assertJsonPath('data.installed', '1.1.0')
        ->assertJsonPath('data.update_available', false)
        ->assertJsonPath('data.update', null)
        ->assertJsonPath('data.last_update.version', '1.1.0')
        ->assertJsonPath('data.last_update.from', '1.0.0')
        ->assertJsonPath('data.last_update.verified_by', $this->algorithms);
});

it('refuses a zip changed after it was signed', function () {
    ($this->publish)('1.1.0');
    $zip = $this->files[UPDATE_TEST_ZIP_URL];
    $this->files[UPDATE_TEST_ZIP_URL] = substr($zip, 0, -1) . chr(ord(substr($zip, -1)) ^ 1);

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', 'The release was refused because its signature could not be verified: The ed25519 signature does not match.')
        ->assertJsonPath('data.update.verified_by', []);

    expect(($this->site)())->toBe($this->before)
        ->and(array_map(basename(...), glob($this->workspace . '/*')))->toBe(['state.json', 'update.lock']);
});

it('refuses a zip signed with another key', function () {
    ($this->publish)('1.1.0');
    $this->factory->keyPair(ReleaseSignature::ED25519);

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', 'The release was refused because its signature could not be verified: The ed25519 signature does not match.');

    expect(($this->site)())->toBe($this->before);
});

it('refuses a zip whose ML-DSA-87 signature is wrong', function () {
    ($this->publish)('1.1.0');
    $this->files[UPDATE_TEST_ZIP_URL . '.ml-dsa-87.sig'] = str_repeat("\0", 4627);

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', 'The release was refused because its signature could not be verified: The ml-dsa-87 signature does not match.');

    expect(($this->site)())->toBe($this->before);
})->skip(fn() => ! ReleaseFactory::quantumSafe(), 'OpenSSL 3.5 or later is required.');

it('refuses to start a release lacking a signature this server checks', function () {
    ($this->publish)('1.1.0', signWith: [ReleaseSignature::ED25519]);

    $this->postJson('/api/update')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Version 1.1.0 is not signed with ml-dsa-87.');

    expect(($this->downloads)())->toBe(0);
})->skip(fn() => ! ReleaseFactory::quantumSafe(), 'OpenSSL 3.5 or later is required.');

it('says it cannot verify, and downloads nothing, while the public keys are absent', function () {
    ($this->publish)('1.1.0');
    File::cleanDirectory($this->factory->keys);

    $this->getJson('/api/update')
        ->assertOk()
        ->assertJsonPath('data.blockers', [Updater::CANNOT_VERIFY])
        ->assertJsonPath('data.verifiable_with', [])
        ->assertJsonPath('data.update_available', true);

    $this->postJson('/api/update')->assertUnprocessable()->assertJsonPath('message', 'This installation cannot update itself.');
    $this->postJson('/api/update/step')->assertOk()->assertJsonPath('data.update', null);

    expect(($this->downloads)())->toBe(0)
        ->and(($this->site)())->toBe($this->before);
});

it('fails an update whose public keys disappear before the verification', function () {
    ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();
    $this->postJson('/api/update/step')->assertJsonPath('data.update.phase', Updater::VERIFY);

    File::cleanDirectory($this->factory->keys);

    $this->postJson('/api/update/step')
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', 'The release was refused because its signature could not be verified: This server cannot verify Ed25519 signatures.');

    expect(($this->site)())->toBe($this->before);
});

it('refuses a zip whose version is not the announced one', function (Closure $entries, string $error) {
    ($this->publish)('1.1.0', $entries(ReleaseFactory::entries('1.1.0')));

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', $error);

    expect(($this->site)())->toBe($this->before);
})->with([
    'current.php names another version' => [fn(array $entries) => [...$entries, 'current.php' => "<?php return '1.2.0';\n"], 'The current.php of the zip names version 1.2.0 instead of 1.1.0.'],
    'VERSION holds another version' => [fn(array $entries) => [...$entries, 'releases/1.1.0/VERSION' => "1.2.0\n"], 'The release in the zip is version 1.2.0 instead of 1.1.0.'],
]);

it('refuses the zip of another version announced as the latest one', function () {
    ($this->publish)('1.2.0', announce: '1.1.0');

    ($this->runUpdate)()->assertJsonPath('data.update.phase', Updater::FAILED);

    expect(($this->site)())->toBe($this->before);
});

it('refuses a zip holding an entry outside the layout of a release', function (string $name) {
    ($this->publish)('1.1.0', [...ReleaseFactory::entries('1.1.0'), $name => 'x']);

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', "The zip holds {$name}, which is not part of a release.");

    expect(($this->site)())->toBe($this->before);
})->with([
    'absolute' => '/srv/evil.php',
    'parent' => 'public/../../evil.php',
    'another release' => 'releases/0.9.0/app/Evil.php',
    'storage' => 'storage/database.sqlite',
    'environment' => '.env',
]);

it('refuses a zip holding a symbolic link', function () {
    ($this->publish)('1.1.0', [...ReleaseFactory::entries('1.1.0'), 'public/link' => '/etc/passwd'], links: ['public/link']);

    ($this->runUpdate)()
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', 'The zip holds public/link, a symbolic link.');

    expect(($this->site)())->toBe($this->before);
});

it('refuses a downgrade and a reinstall of the same version', function (string $version) {
    ($this->publish)($version);

    $this->getJson('/api/update')->assertOk()->assertJsonPath('data.update_available', false);
    $this->postJson('/api/update')
        ->assertUnprocessable()
        ->assertJsonPath('message', "Version {$version} is not newer than the installed version 1.0.0.");

    expect(($this->downloads)())->toBe(0)
        ->and(($this->site)())->toBe($this->before);
})->with(['downgrade' => '0.9.0', 'same version' => '1.0.0']);

it('resumes an extraction cut short by the host', function () {
    $archive = ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();

    do {
        $response = $this->postJson('/api/update/step')->assertOk();
    } while ($response->json('data.update.phase') !== Updater::EXTRACT || $response->json('data.update.progress.done') < 5);

    // A step killed while writing an entry: its lock went with it, its
    // marker and a half-written staging file remain.
    $state = json_decode(file_get_contents($this->workspace . '/state.json'), true);
    file_put_contents($this->workspace . '/state.json', json_encode([...$state, 'running_since' => time() - 30]));
    file_put_contents($this->workspace . '/entry.tmp', 'half');

    $response = $this->postJson('/api/update/step')->assertOk()->assertJsonPath('data.update.phase', Updater::EXTRACT);

    expect($response->json('data.update.progress.done'))->toBe(6);

    while (in_array($response->json('data.update.phase'), Updater::RUNNING, true)) {
        $response = $this->postJson('/api/update/step');
    }

    $response->assertJsonPath('data.update.phase', Updater::DONE);

    expect(($this->site)())->toBe(($this->plainExtraction)($archive));
});

it('gives up once three steps in a row died before recording their progress', function () {
    ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();
    $this->postJson('/api/update/step')->assertOk();

    $state = json_decode(file_get_contents($this->workspace . '/state.json'), true);
    file_put_contents($this->workspace . '/state.json', json_encode([...$state, 'running_since' => time(), 'interruptions' => 2]));

    $this->postJson('/api/update/step')
        ->assertJsonPath('data.update.phase', Updater::FAILED)
        ->assertJsonPath('data.update.error', 'The server stopped the update 3 times in a row before it could record its progress.');

    expect(($this->site)())->toBe($this->before)
        ->and(array_map(basename(...), glob($this->workspace . '/*')))->toBe(['state.json', 'update.lock']);
});

it('lets one request work at a time and shows the others the progress', function () {
    ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();
    $before = file_get_contents($this->workspace . '/state.json');

    $lock = fopen($this->workspace . '/update.lock', 'c');
    flock($lock, LOCK_EX);

    $this->postJson('/api/update/step')
        ->assertOk()
        ->assertJsonPath('data.update.phase', Updater::DOWNLOAD)
        ->assertJsonPath('data.update.busy', true);
    $this->postJson('/api/update')->assertOk()->assertJsonPath('data.update.phase', Updater::DOWNLOAD);

    expect(file_get_contents($this->workspace . '/state.json'))->toBe($before)
        ->and(($this->downloads)())->toBe(0);

    flock($lock, LOCK_UN);
    fclose($lock);

    $this->postJson('/api/update/step')
        ->assertOk()
        ->assertJsonPath('data.update.phase', Updater::VERIFY)
        ->assertJsonPath('data.update.busy', false);
});

it('joins the update under way instead of starting a second one', function () {
    ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();
    $this->postJson('/api/update/step')->assertOk()->assertJsonPath('data.update.phase', Updater::VERIFY);
    $started = json_decode(file_get_contents($this->workspace . '/state.json'), true)['started_at'];

    $this->signIn(User::factory()->admin()->create(['api_key' => 'other-key']))
        ->postJson('/api/update')
        ->assertOk()
        ->assertJsonPath('data.update.version', '1.1.0')
        ->assertJsonPath('data.update.phase', Updater::VERIFY);

    expect(json_decode(file_get_contents($this->workspace . '/state.json'), true)['started_at'])->toBe($started)
        ->and(collect(Http::recorded())->filter(fn(array $pair): bool => $pair[0]->url() === UPDATE_TEST_ZIP_URL)->count())->toBe(1);
});

it('restarts a failed update from the beginning', function () {
    ($this->publish)('1.1.0');
    $genuine = $this->files[UPDATE_TEST_ZIP_URL];
    $this->files[UPDATE_TEST_ZIP_URL] = strrev($genuine);

    ($this->runUpdate)()->assertJsonPath('data.update.phase', Updater::FAILED);

    $this->files[UPDATE_TEST_ZIP_URL] = $genuine;

    ($this->runUpdate)()->assertJsonPath('data.update.phase', Updater::DONE);

    expect(file_get_contents($this->root . '/current.php'))->toBe("<?php return '1.1.0';\n");
});

it('restarts an update abandoned for ten minutes', function () {
    ($this->publish)('1.1.0');
    $this->postJson('/api/update')->assertOk();
    $this->postJson('/api/update/step')->assertOk();

    $state = json_decode(file_get_contents($this->workspace . '/state.json'), true);
    file_put_contents($this->workspace . '/state.json', json_encode([...$state, 'updated_at' => time() - Updater::ABANDONED_AFTER - 1]));

    $this->postJson('/api/update')
        ->assertOk()
        ->assertJsonPath('data.update.phase', Updater::DOWNLOAD)
        ->assertJsonPath('data.update.progress.done', 0);

    expect(glob($this->workspace . '/*.zip'))->toBe([]);
});

it('says why it cannot update instead of offering to', function (?string $root, array $overrides, string $blocker) {
    ($this->publish)('1.1.0');
    ($this->useUpdater)($root === 'site' ? $this->root : $root, $overrides);

    $this->getJson('/api/update')->assertOk()->assertJsonPath('data.blockers', [$blocker]);
    $this->postJson('/api/update')->assertUnprocessable()->assertJsonPath('message', 'This installation cannot update itself.');

    expect(($this->downloads)())->toBe(0);
})->with([
    'development checkout' => [null, [], Updater::NOT_DEPLOYED],
    'zip extension missing' => ['site', ['zip' => false], Updater::NO_ZIP],
    'HTTPS missing' => ['site', ['https' => false], Updater::NO_HTTPS],
]);

it('says it cannot update a site root PHP cannot write to', function () {
    ($this->publish)('1.1.0');
    chmod($this->root, 0o555);

    $this->getJson('/api/update')->assertOk()->assertJsonPath('data.blockers', [Updater::NOT_WRITABLE]);
    $this->postJson('/api/update')->assertUnprocessable();

    expect(($this->downloads)())->toBe(0);
})->skip(fn() => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes anywhere.');

it('does not ask the release source when PHP cannot open HTTPS connections', function () {
    ($this->useUpdater)($this->root, ['https' => false]);

    $this->getJson('/api/update')->assertOk()->assertJsonPath('data.latest', null)->assertJsonPath('data.checked_at', null);
    $this->postJson('/api/update/check')->assertUnprocessable();

    Http::assertNothingSent();
});

it('refuses to start without the disk space the update needs', function () {
    ($this->publish)('1.1.0');
    ($this->useUpdater)($this->root, ['free' => 1_000_000.0]);

    $this->postJson('/api/update')
        ->assertUnprocessable()
        ->assertJsonPath('message', fn(string $message): bool => str_starts_with($message, 'The update needs ') && str_ends_with($message, ', and 1 MB is left.'));

    expect(($this->downloads)())->toBe(0);
});

it('words its refusals in the language of the reader', function () {
    ($this->publish)('1.0.0');

    $this->withHeader('Accept-Language', 'fr')
        ->postJson('/api/update')
        ->assertUnprocessable()
        ->assertJsonPath('message', 'La version 1.0.0 n’est pas plus récente que la version installée 1.0.0.');
});
