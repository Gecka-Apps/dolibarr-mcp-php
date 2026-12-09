<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Support\Settings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheStore;
use Illuminate\Contracts\Config\Repository as Config;
use SensitiveParameter;

/**
 * Resolves API keys through GET users/info?includepermissions=1.
 *
 * The cache holds the parsed identity as a plain array, under a key derived
 * from a SHA-256 of the base URL and the API key.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ApiIdentityResolver implements IdentityResolver
{
    /**
     * Create the resolver.
     */
    public function __construct(
        protected DolibarrClientFactory $clients,
        protected Settings $settings,
        protected CacheFactory $cache,
        protected Config $config,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function resolve(#[SensitiveParameter] string $apiKey, ?string $baseUrl = null, bool $fresh = false): DolibarrIdentity
    {
        $key = $this->cacheKey($apiKey, $baseUrl);

        if (! $fresh) {
            $cached = $this->store()->get($key);

            if (is_array($cached)) {
                return $this->identity($cached);
            }
        }

        $attributes = $this->fetch($apiKey, $baseUrl);

        $this->store()->put($key, $attributes, (int) $this->config->get('dolibarr.identity.cache_ttl', 60));

        return $this->identity($attributes);
    }

    /**
     * {@inheritDoc}
     *
     * Only the entry for the configured instance URL is dropped.
     */
    public function forget(#[SensitiveParameter] string $apiKey): void
    {
        $this->store()->forget($this->cacheKey($apiKey, null));
    }

    /**
     * Query Dolibarr and normalise the answer.
     *
     * Dolibarr answers 401 for an unknown key and for a disabled or expired
     * user, and 403 for a valid key whose owner, not being an
     * administrator, lacks both user.self.creer and user.user.lire,
     * without which users/info is closed.
     *
     * @return array{id: int, login: string, name: string|null, email: string|null, admin: bool, rights: list<string>}
     *
     * @throws InvalidApiKeyException
     * @throws IdentityForbiddenException
     * @throws DolibarrApiException
     */
    protected function fetch(#[SensitiveParameter] string $apiKey, ?string $baseUrl): array
    {
        try {
            $info = $this->clients->forKey($apiKey, $baseUrl)->get('users/info', ['includepermissions' => 1]);
        } catch (InvalidApiKeyException $e) {
            throw $e;
        } catch (DolibarrApiException $e) {
            throw match ($e->status) {
                401 => new InvalidApiKeyException('Dolibarr rejected the API key: ' . $e->getMessage(), 401),
                403 => new IdentityForbiddenException(
                    'Dolibarr accepts the API key but does not let its owner read their own user record (GET users/info): grant the user the "Create/modify its own user info" right (user.self.creer) or the "Read users" right (user.user.lire). Dolibarr said: ' . $e->getMessage(),
                    403,
                ),
                default => $e,
            };
        }

        if (! is_array($info) || ! is_numeric($info['id'] ?? null) || ! is_string($info['login'] ?? null)) {
            throw new DolibarrApiException(
                'Dolibarr answered GET users/info with an unexpected payload. Check the API URL.',
                200,
                __('the answer to GET users/info is not a Dolibarr user record. Check the address.'),
            );
        }

        $status = $info['status'] ?? $info['statut'] ?? null;
        if (is_numeric($status) && (int) $status === 0) {
            throw new InvalidApiKeyException("The Dolibarr user {$info['login']} is disabled.", 401);
        }

        return [
            'id' => (int) $info['id'],
            'login' => $info['login'],
            'name' => $this->fullName($info),
            'email' => is_string($info['email'] ?? null) && $info['email'] !== '' ? $info['email'] : null,
            'admin' => self::granted($info['admin'] ?? null),
            'rights' => $this->flattenRights($info['rights'] ?? []),
        ];
    }

    /**
     * Build the identity from normalised attributes.
     *
     * @param  array<mixed>  $attributes
     */
    protected function identity(array $attributes): DolibarrIdentity
    {
        return new DolibarrIdentity(
            id: (int) $attributes['id'],
            login: (string) $attributes['login'],
            name: $attributes['name'] ?? null,
            email: $attributes['email'] ?? null,
            admin: (bool) $attributes['admin'],
            rights: array_values($attributes['rights'] ?? []),
        );
    }

    /**
     * "Firstname Lastname", or null when both are empty.
     *
     * @param  array<mixed>  $info
     */
    protected function fullName(array $info): ?string
    {
        $parts = array_filter(
            [$info['firstname'] ?? null, $info['lastname'] ?? null],
            fn(mixed $part): bool => is_string($part) && trim($part) !== '',
        );

        return $parts === [] ? null : trim(implode(' ', $parts));
    }

    /**
     * Dotted paths of the granted leaves of the Dolibarr rights tree:
     * {"facture": {"lire": 1}, "societe": {"client": {"voir": "1"}}} gives
     * "facture.lire" and "societe.client.voir".
     *
     * @return list<string>
     */
    protected function flattenRights(mixed $node, string $prefix = ''): array
    {
        if (! is_array($node)) {
            return $prefix !== '' && self::granted($node) ? [$prefix] : [];
        }

        $paths = [];
        foreach ($node as $segment => $child) {
            array_push($paths, ...$this->flattenRights($child, $prefix === '' ? (string) $segment : "{$prefix}.{$segment}"));
        }

        if ($prefix === '') {
            sort($paths);
        }

        return $paths;
    }

    /**
     * Whether a Dolibarr flag is set. Dolibarr sends 1, "1" or true for a
     * granted right, and "0" is a denial.
     */
    protected static function granted(mixed $value): bool
    {
        return in_array($value, [1, '1', true], true);
    }

    /**
     * Cache key of a key and instance pair. The raw key never reaches the
     * cache store.
     */
    protected function cacheKey(#[SensitiveParameter] string $apiKey, ?string $baseUrl): string
    {
        $baseUrl = rtrim($baseUrl ?? $this->settings->dolibarrUrl() ?? '', '/');

        return 'dolibarr.identity.' . hash('sha256', $baseUrl . "\n" . $apiKey);
    }

    /**
     * Cache store holding resolved identities.
     */
    protected function store(): CacheStore
    {
        return $this->cache->store($this->config->get('dolibarr.identity.cache_store'));
    }
}
