<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheStore;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;

/**
 * Reads the version from GET status, which every Dolibarr from 14 to 24
 * opens to any user with an API key, external users included, whatever
 * their rights.
 *
 * The version is cached per instance for version.cache_ttl seconds, so an
 * upgrade shows within that delay. When the read fails (Dolibarr down,
 * the endpoint closed by API_ENDPOINT_RULES, an unexpected answer), the
 * last version read from that instance stands in, or an unknown version
 * when none was ever read; that answer is cached for version.retry_ttl
 * seconds so a failing instance is not asked on every request.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class StatusVersionResolver implements VersionResolver
{
    /**
     * Create the resolver.
     */
    public function __construct(
        protected Settings $settings,
        protected CacheFactory $cache,
        protected Config $config,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function resolve(DolibarrClient $client, ?string $baseUrl = null): DolibarrVersion
    {
        $key = $this->cacheKey($baseUrl);
        $cached = $this->store()->get($key);

        if (is_string($cached)) {
            return DolibarrVersion::parse($cached);
        }

        $version = $this->fetch($client);

        if ($version->known()) {
            $this->store()->put($key, $version->value, (int) $this->config->get('dolibarr.version.cache_ttl', 600));
            $this->store()->forever("{$key}.last", $version->value);

            return $version;
        }

        $last = $this->store()->get("{$key}.last");
        $version = DolibarrVersion::parse($last);

        $this->store()->put($key, (string) $version->value, (int) $this->config->get('dolibarr.version.retry_ttl', 60));

        return $version;
    }

    /**
     * Version reported by GET status, unknown when it cannot be read.
     */
    protected function fetch(DolibarrClient $client): DolibarrVersion
    {
        try {
            $status = $client->get('status');
        } catch (DolibarrApiException $e) {
            Log::warning('The Dolibarr version could not be read', ['status' => $e->status, 'message' => $e->getMessage()]);

            return new DolibarrVersion();
        }

        $version = DolibarrVersion::parse(is_array($status) && is_array($status['success'] ?? null) ? ($status['success']['dolibarr_version'] ?? null) : null);

        if (! $version->known()) {
            Log::warning('Dolibarr answered GET status without a version');
        }

        return $version;
    }

    /**
     * Cache key of an instance.
     */
    protected function cacheKey(?string $baseUrl): string
    {
        return 'dolibarr.version.' . hash('sha256', rtrim($baseUrl ?? $this->settings->dolibarrUrl() ?? '', '/'));
    }

    /**
     * Cache store holding the versions.
     */
    protected function store(): CacheStore
    {
        return $this->cache->store($this->config->get('dolibarr.version.cache_store'));
    }
}
