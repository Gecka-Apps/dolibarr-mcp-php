<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Release\InvalidReleaseArchiveException;
use App\Support\Release\ReleaseArchive;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\ReleaseFactory;

beforeEach(function () {
    $this->factory = new ReleaseFactory(storage_path('framework/testing/archive-' . Str::random(8)));
    $this->staging = $this->factory->directory . '/entry.tmp';
});

afterEach(function () {
    File::deleteDirectory($this->factory->directory);
});

it('accepts the layout of a release of the version', function (string $name) {
    expect(ReleaseArchive::permitted($name, '1.1.0'))->toBeTrue();
})->with([
    '.htaccess', 'current.php', 'public/', 'releases/', 'releases/1.1.0/', 'public/index.php',
    'public/build/assets/app-x1.js', 'releases/1.1.0/VERSION', 'releases/1.1.0/vendor/a/b.php',
]);

it('refuses names outside the layout of a release of the version', function (string $name) {
    expect(ReleaseArchive::permitted($name, '1.1.0'))->toBeFalse();
})->with([
    'absolute' => '/etc/passwd',
    'absolute Windows' => 'C:/site/current.php',
    'parent' => '../current.php',
    'parent inside' => 'releases/1.1.0/../../current.php',
    'dots in a name' => 'public/a..b',
    'backslash' => 'public\\index.php',
    'another release' => 'releases/1.0.9/app/Evil.php',
    'release folder as a file' => 'releases/1.1.0',
    'other root folder' => 'storage/database.sqlite',
    'environment file' => '.env',
    'other root file' => 'index.php',
    'public as a file' => 'public',
    'current.php as a folder' => 'current.php/',
    'empty segment' => 'public//index.php',
    'dot segment' => 'public/./index.php',
    'control character' => "public/in\ndex.php",
    'empty' => '',
]);

it('reports the files and their size once the zip is a release of the version', function () {
    $zip = new ReleaseArchive($this->factory->zip('release.zip', ReleaseFactory::entries('1.1.0')));
    $files = array_filter(ReleaseFactory::entries('1.1.0'), fn(?string $contents): bool => $contents !== null);

    expect($zip->inspect('1.1.0'))->toBe([
        'files' => count($files),
        'bytes' => array_sum(array_map(strlen(...), $files)),
    ]);
});

it('refuses a zip that is not a release of the announced version', function (Closure $entries, string $message) {
    $zip = new ReleaseArchive($this->factory->zip('release.zip', $entries(ReleaseFactory::entries('1.1.0'))));

    expect(fn() => $zip->inspect('1.1.0'))->toThrow(InvalidReleaseArchiveException::class, $message);
})->with([
    'another current.php' => [fn(array $entries) => [...$entries, 'current.php' => "<?php return '1.2.0';\n"], 'The current.php of the zip names version :embedded instead of :version.'],
    'another VERSION' => [fn(array $entries) => [...$entries, 'releases/1.1.0/VERSION' => "1.0.0\n"], 'The release in the zip is version :embedded instead of :version.'],
    'no current.php' => [fn(array $entries) => array_diff_key($entries, ['current.php' => true]), 'The zip lacks :entry.'],
    'no VERSION' => [fn(array $entries) => array_diff_key($entries, ['releases/1.1.0/VERSION' => true]), 'The zip lacks :entry.'],
    'no checksums' => [fn(array $entries) => array_diff_key($entries, ['releases/1.1.0/checksums.txt' => true]), 'The zip lacks :entry.'],
    'an entry outside' => [fn(array $entries) => [...$entries, 'storage/database.sqlite' => 'x'], 'The zip holds :entry, which is not part of a release.'],
    'a parent path' => [fn(array $entries) => [...$entries, 'public/../../evil.php' => 'x'], 'The zip holds :entry, which is not part of a release.'],
    'an absolute path' => [fn(array $entries) => [...$entries, '/srv/evil.php' => 'x'], 'The zip holds :entry, which is not part of a release.'],
    'another release' => [fn(array $entries) => [...$entries, 'releases/1.0.0/app/Evil.php' => 'x'], 'The zip holds :entry, which is not part of a release.'],
]);

it('refuses a symbolic link', function () {
    $entries = [...ReleaseFactory::entries('1.1.0'), 'public/link' => '/etc/passwd'];
    $zip = new ReleaseArchive($this->factory->zip('release.zip', $entries, ['public/link']));

    expect(fn() => $zip->inspect('1.1.0'))->toThrow(InvalidReleaseArchiveException::class, 'The zip holds :entry, a symbolic link.');
});

it('refuses an entry that comes twice', function () {
    $entries = [...ReleaseFactory::entries('1.1.0'), 'public/aaaa1.txt' => 'one', 'public/aaaa2.txt' => 'two'];
    $path = $this->factory->zip('release.zip', $entries);

    // Same length, so the offsets in the central directory stay right.
    file_put_contents($path, str_replace('public/aaaa2.txt', 'public/aaaa1.txt', (string) file_get_contents($path)));

    expect(fn() => (new ReleaseArchive($path))->inspect('1.1.0'))->toThrow(InvalidReleaseArchiveException::class);
});

it('refuses a file that is not a zip', function () {
    file_put_contents($path = $this->factory->directory . '/release.zip', random_bytes(512));

    expect(fn() => new ReleaseArchive($path))->toThrow(InvalidReleaseArchiveException::class, 'The downloaded file is not a readable zip.');
});

it('extracts every entry but current.php, as a plain extraction does', function () {
    $path = $this->factory->zip('release.zip', ReleaseFactory::entries('1.1.0'));
    $root = $this->factory->directory . '/site';
    $plain = $this->factory->directory . '/plain';
    mkdir($root);

    $zip = new ZipArchive();
    $zip->open($path);
    $zip->extractTo($plain);
    $zip->close();
    unlink($plain . '/current.php');

    $next = (new ReleaseArchive($path))->extract($root, '1.1.0', 0, hrtime(true) + 10_000_000_000, $this->staging, fn() => null);

    expect($next)->toBe(count(ReleaseFactory::entries('1.1.0')))
        ->and(ReleaseFactory::tree($root))->toBe(ReleaseFactory::tree($plain))
        ->and($this->staging)->not->toBeFile();
});

it('extracts one entry per call once the deadline has passed and resumes where it stopped', function () {
    $path = $this->factory->zip('release.zip', ReleaseFactory::entries('1.1.0'));
    $root = $this->factory->directory . '/site';
    mkdir($root);
    $archive = new ReleaseArchive($path);
    $next = 0;
    $calls = 0;

    while ($next < $archive->count()) {
        $next = $archive->extract($root, '1.1.0', $next, hrtime(true) - 1, $this->staging, fn() => null);
        $calls++;
    }

    expect($calls)->toBe($archive->count())
        ->and(file_get_contents($root . '/releases/1.1.0/VERSION'))->toBe("1.1.0\n")
        ->and($root . '/current.php')->not->toBeFile();
});

it('refuses an entry whose contents do not match its CRC', function () {
    $entries = [...ReleaseFactory::entries('1.1.0'), 'public/data.txt' => str_repeat('A', 64)];
    $path = $this->factory->directory . '/release.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);

    foreach ($entries as $name => $contents) {
        $contents === null ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $contents);
    }

    $zip->setCompressionName('public/data.txt', ZipArchive::CM_STORE);
    $zip->close();

    file_put_contents($path, str_replace(str_repeat('A', 64), str_repeat('A', 63) . 'B', (string) file_get_contents($path)));
    $root = $this->factory->directory . '/site';
    mkdir($root);

    expect(fn() => (new ReleaseArchive($path))->extract($root, '1.1.0', 0, hrtime(true) + 10_000_000_000, $this->staging, fn() => null))
        ->toThrow(InvalidReleaseArchiveException::class, 'The zip entry :entry is damaged.')
        ->and($root . '/public/data.txt')->not->toBeFile();
});
