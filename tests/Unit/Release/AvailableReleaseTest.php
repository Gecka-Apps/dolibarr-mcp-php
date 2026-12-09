<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Support\Release\AvailableRelease;

/**
 * GitHub's answer for a release of a version, with the given assets.
 *
 * @param  list<array<string, mixed>>  $assets
 * @return array<string, mixed>
 */
function availableReleaseAnswer(string $tag, array $assets): array
{
    return ['tag_name' => $tag, 'html_url' => "https://github.com/o/r/releases/tag/{$tag}", 'published_at' => '2026-12-01T10:00:00Z', 'assets' => $assets];
}

/**
 * An asset of a release.
 *
 * @return array<string, mixed>
 */
function availableReleaseAsset(string $name, string $scheme = 'https'): array
{
    return ['name' => $name, 'browser_download_url' => "{$scheme}://objects.example/{$name}", 'size' => 100];
}

it('reads the zip and its signatures from the assets named after the version', function () {
    $release = AvailableRelease::fromGitHub(availableReleaseAnswer('v1.2.0', [
        availableReleaseAsset('dolibarr-mcp-1.2.0.zip'),
        availableReleaseAsset('dolibarr-mcp-1.2.0.zip.ed25519.sig'),
        availableReleaseAsset('dolibarr-mcp-1.2.0.zip.ml-dsa-87.sig'),
        availableReleaseAsset('dolibarr-mcp-1.1.0.zip'),
        availableReleaseAsset('dolibarr-mcp-1.2.0.zip.sha256'),
    ]));

    expect($release->version)->toBe('1.2.0')
        ->and($release->archive['url'])->toBe('https://objects.example/dolibarr-mcp-1.2.0.zip')
        ->and(array_keys($release->signatures))->toBe(['ed25519', 'ml-dsa-87'])
        ->and(AvailableRelease::fromArray($release->toArray()))->toEqual($release);
});

it('refuses an answer that is not a release of this software with its zip', function (array $answer) {
    expect(AvailableRelease::fromGitHub($answer))->toBeNull();
})->with([
    'no version' => [availableReleaseAnswer('nightly', [availableReleaseAsset('dolibarr-mcp-nightly.zip')])],
    'no zip' => [availableReleaseAnswer('v1.2.0', [availableReleaseAsset('dolibarr-mcp-1.2.0.tar.gz')])],
    'zip of another version' => [availableReleaseAnswer('v1.2.0', [availableReleaseAsset('dolibarr-mcp-1.1.0.zip')])],
    'zip over plain http' => [availableReleaseAnswer('v1.2.0', [availableReleaseAsset('dolibarr-mcp-1.2.0.zip', 'http')])],
    'empty' => [[]],
]);

it('accepts plain http addresses from a source reached over plain http', function () {
    $release = AvailableRelease::fromGitHub(
        ['tag_name' => '1.2.0', 'html_url' => 'http://mirror.example/1.2.0', 'assets' => [availableReleaseAsset('dolibarr-mcp-1.2.0.zip', 'http')]],
        allowHttp: true,
    );

    expect($release?->archive['url'])->toBe('http://objects.example/dolibarr-mcp-1.2.0.zip')
        ->and($release?->publishedAt)->toBeNull();
});
