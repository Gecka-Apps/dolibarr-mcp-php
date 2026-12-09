<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Support;

use App\Support\Release\ReleaseSignature;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Small release zips laid out like those of bin/build-release, the key
 * pairs to sign them with the openssl command, and sites to extract them
 * over, all inside one scratch folder.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final class ReleaseFactory
{
    /**
     * Folder holding the public keys the server verifies with.
     */
    public readonly string $keys;

    /**
     * Create the factory in a scratch folder.
     */
    public function __construct(public readonly string $directory)
    {
        $this->keys = $directory . '/keys';
        File::ensureDirectoryExists($this->keys);
    }

    /**
     * Entries of a release zip, contents by name, null for a folder, in the
     * order bin/build-release adds them: current.php last.
     *
     * @return array<string, string|null>
     */
    public static function entries(string $version): array
    {
        $release = "releases/{$version}";

        return [
            '.htaccess' => "RewriteEngine On\n",
            'public/' => null,
            'public/.htaccess' => "Options -MultiViews\n",
            'public/build/' => null,
            'public/build/assets/' => null,
            "public/build/assets/app-{$version}.js" => str_repeat("console.log('{$version}');\n", 40),
            "public/build/manifest-{$version}.json" => '{"resources/js/app.js":{"file":"assets/app-' . $version . '.js"}}',
            'public/index.php' => "<?php require dirname(__DIR__) . '/current.php';\n",
            'releases/' => null,
            "{$release}/" => null,
            "{$release}/VERSION" => "{$version}\n",
            "{$release}/app/" => null,
            "{$release}/app/Example.php" => str_repeat("<?php // release {$version}\n", 60),
            "{$release}/bootstrap/" => null,
            "{$release}/bootstrap/release.php" => "<?php\n",
            "{$release}/checksums.txt" => "0\n",
            'current.php' => "<?php return '{$version}';\n",
        ];
    }

    /**
     * Write a zip.
     *
     * @param  array<string, string|null>  $entries  contents by name, null for a folder
     * @param  list<string>  $links  names stored as symbolic links
     */
    public function zip(string $name, array $entries, array $links = []): string
    {
        $path = "{$this->directory}/{$name}";
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $entry => $contents) {
            if ($contents === null) {
                $zip->addEmptyDir(rtrim($entry, '/'));
                $mode = 0o40755;
            } else {
                $zip->addFromString($entry, $contents);
                $mode = in_array($entry, $links, true) ? 0o120777 : 0o100644;
            }

            $zip->setExternalAttributesName($contents === null ? rtrim($entry, '/') . '/' : $entry, ZipArchive::OPSYS_UNIX, $mode << 16);
        }

        $zip->close();

        return $path;
    }

    /**
     * Create the key pair of an algorithm, its public half where the
     * server reads it.
     */
    public function keyPair(string $algorithm): void
    {
        $private = "{$this->directory}/{$algorithm}.private.pem";

        Process::run(['openssl', 'genpkey', '-algorithm', strtoupper($algorithm), '-out', $private])->throw();
        Process::run(['openssl', 'pkey', '-in', $private, '-pubout', '-out', "{$this->keys}/{$algorithm}.pem"])->throw();
    }

    /**
     * Create a key pair for every algorithm this OpenSSL knows.
     *
     * @return list<string> the algorithms
     */
    public function keyPairs(): array
    {
        $algorithms = self::quantumSafe() ? ReleaseSignature::ALGORITHMS : [ReleaseSignature::ED25519];

        foreach ($algorithms as $algorithm) {
            $this->keyPair($algorithm);
        }

        return $algorithms;
    }

    /**
     * Sign a zip with the private key of an algorithm.
     *
     * @return string the raw signature
     */
    public function sign(string $archive, string $algorithm): string
    {
        $signature = "{$archive}.{$algorithm}.sig";

        Process::run(['openssl', 'pkeyutl', '-sign', '-inkey', "{$this->directory}/{$algorithm}.private.pem", '-rawin', '-in', $archive, '-out', $signature])->throw();

        return (string) file_get_contents($signature);
    }

    /**
     * A site root running a version, as left by extracting its zip, with a
     * .env file and a storage folder of its own.
     */
    public function site(string $name, string $version): string
    {
        $root = "{$this->directory}/{$name}";
        File::ensureDirectoryExists("{$root}/storage/app");

        $zip = new ZipArchive();
        $zip->open($this->zip("{$name}-{$version}.zip", self::entries($version)));
        $zip->extractTo($root);
        $zip->close();

        file_put_contents("{$root}/.env", "APP_KEY=base64:site-secret\n");
        file_put_contents("{$root}/storage/database.sqlite", 'data of the site');

        return $root;
    }

    /**
     * Every file and folder under a root, with the sha256 of each file,
     * keyed by path relative to the root.
     *
     * @param  list<string>  $except  top-level names left out
     * @return array<string, string>
     */
    public static function tree(string $root, array $except = []): array
    {
        $tree = [];
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($entries as $entry) {
            $path = substr($entry->getPathname(), strlen($root) + 1);

            if (in_array(explode('/', $path)[0], $except, true)) {
                continue;
            }

            $tree[$path] = $entry->isDir() ? 'folder' : (string) hash_file('sha256', $entry->getPathname());
        }

        ksort($tree);

        return $tree;
    }

    /**
     * Whether the OpenSSL of PHP knows ML-DSA-87.
     */
    public static function quantumSafe(): bool
    {
        return OPENSSL_VERSION_NUMBER >= 0x30500000;
    }
}
