<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use ZipArchive;

/**
 * A release zip as bin/build-release writes it: the site root's .htaccess,
 * the public/ folder, the release folder releases/<version>/ and, last,
 * current.php naming that version.
 *
 * Checks that the zip holds that layout and nothing else, then extracts it
 * over a site root in bounded batches, leaving current.php to the caller.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ReleaseArchive
{
    /**
     * Files a release zip holds at the site root.
     */
    public const ROOT_FILES = ['.htaccess', 'current.php'];

    /**
     * Folders a release zip holds at the site root.
     */
    public const ROOT_FOLDERS = ['public', 'releases'];

    /**
     * How many entries an extraction goes through between two progress
     * reports.
     */
    public const PROGRESS_EVERY = 250;

    /**
     * Largest current.php or VERSION file read, in bytes.
     */
    protected const SMALL_FILE = 4096;

    protected ZipArchive $zip;

    /**
     * Open a zip.
     *
     * @throws InvalidReleaseArchiveException when it is not a readable zip
     */
    public function __construct(string $path)
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidReleaseArchiveException('The downloaded file is not a readable zip.');
        }

        $this->zip = $zip;
    }

    /**
     * Close the zip.
     */
    public function __destruct()
    {
        $this->zip->close();
    }

    /**
     * Whether an entry name belongs to the layout of a release of the
     * version. A name ending with a slash is a folder.
     */
    public static function permitted(string $name, string $version): bool
    {
        if (
            $name === ''
            || str_contains($name, '..')
            || str_contains($name, '\\')
            || str_starts_with($name, '/')
            || preg_match('/^[A-Za-z]:|[\x00-\x1F\x7F]/', $name) === 1
        ) {
            return false;
        }

        $folder = str_ends_with($name, '/');
        $segments = explode('/', $folder ? substr($name, 0, -1) : $name);

        if (in_array('', $segments, true) || in_array('.', $segments, true)) {
            return false;
        }

        if (count($segments) === 1) {
            return in_array($segments[0], $folder ? self::ROOT_FOLDERS : self::ROOT_FILES, true);
        }

        if ($segments[0] === 'public') {
            return true;
        }

        // releases/<version> itself can only be a folder.
        return $segments[0] === 'releases' && $segments[1] === $version && ($folder || count($segments) > 2);
    }

    /**
     * Number of entries, folders included.
     */
    public function count(): int
    {
        return $this->zip->count();
    }

    /**
     * Check that every entry belongs to the layout of a release of the
     * version, that none is a symbolic link or comes twice, and that the
     * release inside is that version.
     *
     * @return array{files: int, bytes: int} files, and their uncompressed size
     *
     * @throws InvalidReleaseArchiveException
     */
    public function inspect(string $version): array
    {
        $folders = [];
        $files = 0;
        $bytes = 0;

        for ($index = 0; $index < $this->zip->count(); $index++) {
            $entry = $this->entry($index, $version);
            $path = rtrim($entry['name'], '/');

            if (isset($folders[$path])) {
                throw new InvalidReleaseArchiveException('The zip holds :entry twice.', ['entry' => $this->shorten($path)]);
            }

            $folders[$path] = $entry['folder'];

            if (! $entry['folder']) {
                $files++;
                $bytes += $entry['size'];
            }
        }

        $release = "releases/{$version}";

        foreach (['current.php', "{$release}/VERSION", "{$release}/bootstrap/release.php", "{$release}/checksums.txt"] as $required) {
            if (($folders[$required] ?? true) !== false) {
                throw new InvalidReleaseArchiveException('The zip lacks :entry.', ['entry' => $required]);
            }
        }

        // The front controller reads current.php with this same pattern.
        $switched = preg_match("/'([0-9A-Za-z.+-]+)'/", $this->contents('current.php'), $match) === 1 ? $match[1] : '';

        if ($switched !== $version) {
            throw new InvalidReleaseArchiveException('The current.php of the zip names version :embedded instead of :version.', [
                'embedded' => $this->shorten($switched),
                'version' => $version,
            ]);
        }

        $embedded = trim($this->contents("{$release}/VERSION"));

        if ($embedded !== $version) {
            throw new InvalidReleaseArchiveException('The release in the zip is version :embedded instead of :version.', [
                'embedded' => $this->shorten($embedded),
                'version' => $version,
            ]);
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Extract the entries from index $from on over the site root, each file
     * written to the staging path then renamed into place, until every
     * entry is done or the deadline has passed. current.php is skipped.
     *
     * @param  int  $deadline  hrtime(true) value past which no new entry starts
     * @param  string  $staging  temporary file each entry goes through
     * @param  callable(int): void  $progress  told the index of the next entry, every PROGRESS_EVERY entries
     * @return int index of the next entry, count() once all are done
     *
     * @throws UpdateFailedException
     */
    public function extract(string $root, string $version, int $from, int $deadline, string $staging, callable $progress): int
    {
        $count = $this->zip->count();

        for ($index = $from; $index < $count; $index++) {
            if ($index > $from && hrtime(true) >= $deadline) {
                return $index;
            }

            if ($index > $from && ($index - $from) % self::PROGRESS_EVERY === 0) {
                $progress($index);
            }

            $entry = $this->entry($index, $version);

            if ($entry['name'] === 'current.php') {
                continue;
            }

            $path = rtrim($entry['name'], '/');

            if ($entry['folder']) {
                $this->folder($root, $path, $entry['mode']);

                continue;
            }

            $this->folder($root, dirname($path), null);
            $this->write($index, $entry, $staging);

            if (! @rename($staging, "{$root}/{$path}")) {
                @unlink($staging);

                throw new UpdateFailedException('The web server cannot write :path.', ['path' => $path]);
            }
        }

        return $count;
    }

    /**
     * Contents of a small file of the zip.
     *
     * @throws InvalidReleaseArchiveException
     */
    public function contents(string $name): string
    {
        $stat = $this->zip->statName($name);
        $contents = $stat === false || $stat['size'] > self::SMALL_FILE ? false : $this->zip->getFromName($name);

        if ($contents === false) {
            throw new InvalidReleaseArchiveException('The zip entry :entry cannot be read.', ['entry' => $name]);
        }

        return $contents;
    }

    /**
     * Mode a plain extraction gives a file of the zip.
     *
     * @throws InvalidReleaseArchiveException
     */
    public function mode(string $name, string $version): int
    {
        $index = $this->zip->locateName($name);

        if ($index === false) {
            throw new InvalidReleaseArchiveException('The zip lacks :entry.', ['entry' => $name]);
        }

        return $this->fileMode($this->entry($index, $version)['mode']);
    }

    /**
     * An entry, checked against the layout.
     *
     * @return array{name: string, folder: bool, size: int, crc: int, mode: int|null}
     *
     * @throws InvalidReleaseArchiveException
     */
    protected function entry(int $index, string $version): array
    {
        $stat = $this->zip->statIndex($index);

        if ($stat === false) {
            throw new InvalidReleaseArchiveException('The downloaded file is not a readable zip.');
        }

        $name = $stat['name'];
        $folder = str_ends_with($name, '/');

        if (! self::permitted($name, $version) || ($folder && $stat['size'] !== 0)) {
            throw new InvalidReleaseArchiveException('The zip holds :entry, which is not part of a release.', ['entry' => $this->shorten($name)]);
        }

        $mode = null;

        // The upper half of the attributes holds the st_mode of a Unix entry.
        if ($this->zip->getExternalAttributesIndex($index, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX) {
            $type = ($attributes >> 16) & 0o170000;

            if ($type === 0o120000) {
                throw new InvalidReleaseArchiveException('The zip holds :entry, a symbolic link.', ['entry' => $this->shorten($name)]);
            }

            $mode = ($attributes >> 16) & 0o777 ?: null;
        }

        return ['name' => $name, 'folder' => $folder, 'size' => $stat['size'], 'crc' => $stat['crc'], 'mode' => $mode];
    }

    /**
     * Create a folder and its parents under the root. Only a folder created
     * here takes the mode of its entry.
     *
     * @throws UpdateFailedException
     */
    protected function folder(string $root, string $path, ?int $mode): void
    {
        $absolute = $path === '.' ? $root : "{$root}/{$path}";

        if (is_dir($absolute)) {
            return;
        }

        if (! @mkdir($absolute, 0o777, true) && ! is_dir($absolute)) {
            throw new UpdateFailedException('The web server cannot write :path.', ['path' => $path]);
        }

        if ($mode !== null) {
            @chmod($absolute, $mode | 0o700);
        }
    }

    /**
     * Decompress an entry into the staging file, checking its size and its
     * CRC, and give it the mode of the entry.
     *
     * @param  array{name: string, folder: bool, size: int, crc: int, mode: int|null}  $entry
     *
     * @throws UpdateFailedException
     */
    protected function write(int $index, array $entry, string $staging): void
    {
        $in = $this->zip->getStreamIndex($index);

        if ($in === false) {
            throw new InvalidReleaseArchiveException('The zip entry :entry cannot be read.', ['entry' => $this->shorten($entry['name'])]);
        }

        $out = @fopen($staging, 'wb');

        if ($out === false) {
            fclose($in);

            throw new UpdateFailedException('The web server cannot write :path.', ['path' => $staging]);
        }

        $crc = hash_init('crc32b');
        $bytes = 0;

        // A CRC mismatch makes fread() warn and stop, which the size check
        // below then reports.
        try {
            while (($chunk = @fread($in, 65536)) !== false && $chunk !== '') {
                $bytes += strlen($chunk);
                hash_update($crc, $chunk);

                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new UpdateFailedException('The web server cannot write :path. The disk may be full.', ['path' => $staging]);
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        if ($bytes !== $entry['size'] || hash_final($crc) !== sprintf('%08x', $entry['crc'])) {
            @unlink($staging);

            throw new InvalidReleaseArchiveException('The zip entry :entry is damaged.', ['entry' => $this->shorten($entry['name'])]);
        }

        @chmod($staging, $this->fileMode($entry['mode']));
    }

    /**
     * Mode of an extracted file: the one stored for a Unix entry, kept
     * readable and writable by its owner, else the default of the umask.
     */
    protected function fileMode(?int $mode): int
    {
        return $mode === null ? 0o666 & ~umask() : $mode | 0o600;
    }

    /**
     * An entry name cut to a length that fits a message.
     */
    protected function shorten(string $name): string
    {
        $printable = preg_replace('/[\x00-\x1F\x7F]/', '?', $name) ?? '';

        return mb_strlen($printable) > 120 ? mb_substr($printable, 0, 117) . '...' : $printable;
    }
}
