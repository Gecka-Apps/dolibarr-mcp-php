<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Release\IntegrityCheck;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = storage_path('framework/testing/site-' . Str::random(8));
    mkdir($this->root);

    // Writes files under the site root and lists them in the checksums of
    // release 0.1.0, as bin/build-release does.
    $this->extract = function (array $files, array $unlisted = []): void {
        $lines = [];

        foreach ($files + $unlisted as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->root . '/' . $path));
            file_put_contents($this->root . '/' . $path, $contents);

            if (array_key_exists($path, $files)) {
                $lines[] = hash('sha256', $contents) . "\t" . strlen($contents) . "\t" . $path;
            }
        }

        File::ensureDirectoryExists($this->root . '/releases/0.1.0');
        file_put_contents($this->checksums, count($lines) . "\n" . implode('', array_map(fn($line) => $line . "\n", $lines)));
    };

    $this->checksums = $this->root . '/releases/0.1.0/checksums.txt';
    $this->check = new IntegrityCheck($this->root, '0.1.0');
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

it('finds nothing wrong with an intact release', function () {
    ($this->extract)([
        'public/index.php' => '<?php echo 1;',
        'releases/0.1.0/vendor/autoload.php' => '<?php return 1;',
        'releases/0.1.0/empty.txt' => '',
    ]);

    expect($this->check->problems())->toBe([]);
});

it('ignores files the checksums do not list', function () {
    ($this->extract)(['public/index.php' => '<?php echo 1;'], ['.htaccess' => 'original']);

    file_put_contents($this->root . '/.htaccess', 'rewritten by the host');

    expect($this->check->problems())->toBe([]);
});

it('reports a missing file', function () {
    ($this->extract)([
        'public/index.php' => '<?php echo 1;',
        'releases/0.1.0/vendor/autoload.php' => '<?php return 1;',
    ]);

    unlink($this->root . '/releases/0.1.0/vendor/autoload.php');

    expect($this->check->problems())->toBe(['releases/0.1.0/vendor/autoload.php' => IntegrityCheck::MISSING]);
});

it('reports a file that kept only its end', function () {
    $contents = "<?php\n\n" . str_repeat("// padding\n", 40);
    ($this->extract)(['releases/0.1.0/Damaged.php' => $contents]);

    file_put_contents($this->root . '/releases/0.1.0/Damaged.php', substr($contents, -256));

    expect($this->check->problems())->toBe(['releases/0.1.0/Damaged.php' => IntegrityCheck::DAMAGED]);
});

it('reports a file of the right size with other contents', function () {
    ($this->extract)(['releases/0.1.0/Damaged.php' => '<?php echo 1;']);

    file_put_contents($this->root . '/releases/0.1.0/Damaged.php', str_repeat("\0", 13));

    expect($this->check->problems())->toBe(['releases/0.1.0/Damaged.php' => IntegrityCheck::DAMAGED]);
});

it('reports the size problems alone when there are any', function () {
    ($this->extract)([
        'releases/0.1.0/Altered.php' => '<?php echo 1;',
        'releases/0.1.0/Truncated.php' => '<?php echo 2;',
    ]);

    file_put_contents($this->root . '/releases/0.1.0/Altered.php', '<?php echo 9;');
    file_put_contents($this->root . '/releases/0.1.0/Truncated.php', 'echo 2;');

    expect($this->check->problems())->toBe(['releases/0.1.0/Truncated.php' => IntegrityCheck::DAMAGED]);
});

it('reports a missing checksums file', function () {
    expect($this->check->problems())->toBe(['releases/0.1.0/checksums.txt' => IntegrityCheck::MISSING]);
});

it('reports a checksums file that is not whole', function (Closure $damage) {
    ($this->extract)([
        'public/index.php' => '<?php echo 1;',
        'releases/0.1.0/vendor/autoload.php' => '<?php return 1;',
    ]);

    $contents = file_get_contents($this->checksums);
    file_put_contents($this->checksums, $damage($contents));

    expect($this->check->problems())->toBe(['releases/0.1.0/checksums.txt' => IntegrityCheck::DAMAGED]);
})->with([
    'empty' => fn() => fn(string $contents) => '',
    'start lost' => fn() => fn(string $contents) => substr($contents, 40),
    'last line lost' => fn() => fn(string $contents) => substr($contents, 0, strrpos($contents, "\n", -2) + 1),
    'cut within a line' => fn() => fn(string $contents) => substr($contents, 0, -5),
    'malformed line' => fn() => fn(string $contents) => str_replace("\t", ' ', $contents),
]);

it('records a successful check for its own version only', function () {
    mkdir($this->root . '/storage/framework', 0775, true);

    expect($this->check->passed())->toBeFalse();

    $this->check->record();

    expect($this->check->passed())->toBeTrue()
        ->and((new IntegrityCheck($this->root, '0.2.0'))->passed())->toBeFalse();
});

it('records nothing before storage exists', function () {
    $this->check->record();

    expect($this->check->passed())->toBeFalse()
        ->and($this->root . '/storage')->not->toBeDirectory();
});

it('stops a damaged release before its autoloader with a page listing the files', function () {
    $release = $this->root . '/releases/0.1.0';
    $code = [
        'releases/0.1.0/bootstrap/release.php' => file_get_contents(base_path('bootstrap/release.php')),
        'releases/0.1.0/app/Support/Release/IntegrityCheck.php' => file_get_contents(base_path('app/Support/Release/IntegrityCheck.php')),
    ];
    $missing = ['releases/0.1.0/<b>bold</b>.php' => 'x'];

    foreach (range(1, 24) as $i) {
        $missing["releases/0.1.0/vendor/file-{$i}.php"] = 'x';
    }

    ($this->extract)($code + $missing);

    foreach (array_keys($missing) as $path) {
        unlink($this->root . '/' . $path);
    }

    $script = sprintf(
        'define("DOLIBARR_MCP_ROOT", %s); register_shutdown_function(fn() => print("\nstatus " . http_response_code())); require %s;',
        var_export($this->root, true),
        var_export($release . '/bootstrap/release.php', true),
    );

    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    expect($errors)->toBe('')
        ->and($output)->toContain('The installation of Dolibarr MCP is incomplete')
        ->toContain('<li><code>releases/0.1.0/&lt;b&gt;bold&lt;/b&gt;.php</code> (missing)</li>')
        ->toContain('<code>releases/0.1.0/vendor/file-19.php</code>')
        ->not->toContain('file-20.php')
        ->not->toContain('<b>')
        ->not->toContain($this->root)
        ->toContain('And 5 more.')
        ->toEndWith("\nstatus 503")
        ->and($this->root . '/storage')->not->toBeDirectory();
});
