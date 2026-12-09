<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Mcp\Support;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Exceptions\DolibarrApiException;
use Throwable;

/**
 * Dolibarr client recording every call and answering from canned
 * responses keyed by method and path.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class FakeDolibarrClient implements DolibarrClient
{
    /** @var list<array{method: string, path: string, data: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, mixed> */
    protected array $responses = [];

    /**
     * Answer a call with a value, or throw it when it is an exception.
     */
    public function respond(string $method, string $path, mixed $response): static
    {
        $this->responses["{$method} {$path}"] = $response;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $path, array $query = []): mixed
    {
        return $this->call('GET', $path, $query);
    }

    /**
     * {@inheritDoc}
     *
     * Recorded as a GET. A canned 404 gives an empty list, as with the
     * real client.
     */
    public function list(string $path, array $query = []): array
    {
        try {
            $items = $this->call('GET', $path, $query);
        } catch (DolibarrApiException $e) {
            if ($e->status === 404) {
                return [];
            }

            throw $e;
        }

        return is_array($items) ? $items : [];
    }

    /**
     * {@inheritDoc}
     */
    public function post(string $path, array $payload = []): mixed
    {
        return $this->call('POST', $path, $payload);
    }

    /**
     * {@inheritDoc}
     */
    public function put(string $path, array $payload = []): mixed
    {
        return $this->call('PUT', $path, $payload);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $path): mixed
    {
        return $this->call('DELETE', $path, []);
    }

    /**
     * Record a call and return its canned response.
     *
     * @param  array<string, mixed>  $data
     */
    protected function call(string $method, string $path, array $data): mixed
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'data' => $data];

        $response = $this->responses["{$method} {$path}"] ?? null;

        if ($response instanceof Throwable) {
            throw $response;
        }

        return $response;
    }
}
