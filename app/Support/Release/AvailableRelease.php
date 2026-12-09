<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

/**
 * A release published by the release source: its version, its page and
 * the download addresses and sizes of its zip and signatures.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final readonly class AvailableRelease
{
    /**
     * Version numbers bin/build-release accepts.
     */
    public const VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$/';

    /**
     * Create the release.
     *
     * @param  array{url: string, size: int}  $archive
     * @param  array<string, array{url: string, size: int}>  $signatures  by algorithm
     */
    public function __construct(
        public string $version,
        public string $notesUrl,
        public ?string $publishedAt,
        public array $archive,
        public array $signatures,
    ) {}

    /**
     * Name of the zip of a version.
     */
    public static function archiveName(string $version): string
    {
        return "dolibarr-mcp-{$version}.zip";
    }

    /**
     * Read a release from GitHub's answer to GET /repos/{owner}/{repo}/releases/latest.
     *
     * Only assets named after the version count, and only download
     * addresses on https, or on http when the source itself is.
     *
     * @param  array<mixed>  $data
     * @return self|null null when the answer is not a release with a zip
     */
    public static function fromGitHub(array $data, bool $allowHttp = false): ?self
    {
        $tag = $data['tag_name'] ?? null;
        $page = $data['html_url'] ?? null;
        $version = is_string($tag) ? preg_replace('/^v/', '', $tag) : null;

        if ($version === null || preg_match(self::VERSION_PATTERN, $version) !== 1 || ! self::isUrl($page, $allowHttp)) {
            return null;
        }

        $assets = [];

        foreach (is_array($data['assets'] ?? null) ? $data['assets'] : [] as $asset) {
            $name = $asset['name'] ?? null;
            $url = $asset['browser_download_url'] ?? null;
            $size = $asset['size'] ?? null;

            if (is_string($name) && self::isUrl($url, $allowHttp) && is_int($size) && $size > 0) {
                $assets[$name] = ['url' => $url, 'size' => $size];
            }
        }

        $archive = self::archiveName($version);

        if (! isset($assets[$archive])) {
            return null;
        }

        $signatures = [];

        foreach (ReleaseSignature::ALGORITHMS as $algorithm) {
            if (isset($assets[ReleaseSignature::fileName($archive, $algorithm)])) {
                $signatures[$algorithm] = $assets[ReleaseSignature::fileName($archive, $algorithm)];
            }
        }

        $published = $data['published_at'] ?? null;

        return new self($version, $page, is_string($published) ? $published : null, $assets[$archive], $signatures);
    }

    /**
     * Rebuild a release from toArray().
     *
     * @param  array{version: string, notes_url: string, published_at: ?string, archive: array{url: string, size: int}, signatures: array<string, array{url: string, size: int}>}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['version'], $data['notes_url'], $data['published_at'], $data['archive'], $data['signatures']);
    }

    /**
     * The release as plain data, for the cache and the update state.
     *
     * @return array{version: string, notes_url: string, published_at: ?string, archive: array{url: string, size: int}, signatures: array<string, array{url: string, size: int}>}
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'notes_url' => $this->notesUrl,
            'published_at' => $this->publishedAt,
            'archive' => $this->archive,
            'signatures' => $this->signatures,
        ];
    }

    /**
     * Whether the release is newer than a version.
     */
    public function newerThan(string $version): bool
    {
        return version_compare($this->version, $version, '>');
    }

    /**
     * Whether a value is an absolute https address, or http when allowed.
     */
    private static function isUrl(mixed $value, bool $allowHttp): bool
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return $scheme === 'https' || ($allowHttp && $scheme === 'http');
    }
}
