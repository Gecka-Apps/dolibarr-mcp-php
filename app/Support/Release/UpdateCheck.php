<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * The latest release, as last read from the release source and kept in the
 * cache, so the administration page asks the source once in a while only.
 *
 * A failed lookup is kept for a shorter time, along with the release last
 * read, which stays on offer while the source is rate limited or down.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UpdateCheck
{
    public const CACHE_KEY = 'updates.latest';

    /**
     * Create the check.
     *
     * @param  int  $hours  lifetime of a successful lookup
     * @param  int  $retryMinutes  lifetime of a failed one
     */
    public function __construct(
        protected ReleaseSource $source,
        protected Cache $cache,
        protected int $hours,
        protected int $retryMinutes,
    ) {}

    /**
     * The last lookup, null when none is cached.
     *
     * @return array{release: array{version: string, notes_url: string, published_at: ?string, archive: array{url: string, size: int}, signatures: array<string, array{url: string, size: int}>}|null, error: string|null, checked_at: int}|null
     */
    public function cached(): ?array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        return is_array($cached) && array_key_exists('release', $cached) ? $cached : null;
    }

    /**
     * The cached lookup, or a new one when none is cached.
     *
     * @return array{release: array{version: string, notes_url: string, published_at: ?string, archive: array{url: string, size: int}, signatures: array<string, array{url: string, size: int}>}|null, error: string|null, checked_at: int}
     */
    public function latest(): array
    {
        return $this->cached() ?? $this->check();
    }

    /**
     * Ask the source now and cache the answer.
     *
     * @return array{release: array{version: string, notes_url: string, published_at: ?string, archive: array{url: string, size: int}, signatures: array<string, array{url: string, size: int}>}|null, error: string|null, checked_at: int}
     */
    public function check(): array
    {
        try {
            $lookup = ['release' => $this->source->latest()->toArray(), 'error' => null, 'checked_at' => time()];
            $ttl = $this->hours * 3600;
        } catch (ReleaseSourceException $e) {
            $known = $e->transient() ? ($this->cached()['release'] ?? null) : null;
            $lookup = ['release' => $known, 'error' => $e->reason, 'checked_at' => time()];
            $ttl = $this->retryMinutes * 60;
        }

        $this->cache->put(self::CACHE_KEY, $lookup, $ttl);

        return $lookup;
    }

    /**
     * The release of the cached lookup, after a new lookup when none is
     * cached.
     */
    public function release(): ?AvailableRelease
    {
        $release = $this->latest()['release'];

        return $release === null ? null : AvailableRelease::fromArray($release);
    }
}
