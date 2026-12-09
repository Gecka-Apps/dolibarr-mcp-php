<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Support;

use App\Dolibarr\Contracts\DolibarrClient;

/**
 * Dolibarr client forwarding every call to a real one and recording it, so
 * a test can tell whether an argument was refused before reaching Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class RecordingClient implements DolibarrClient
{
    /** @var list<array{method: string, path: string, data: array<string, mixed>}> */
    public array $calls = [];

    /**
     * Wrap a client.
     */
    public function __construct(public readonly DolibarrClient $client) {}

    /**
     * {@inheritDoc}
     */
    public function get(string $path, array $query = []): mixed
    {
        $this->record('GET', $path, $query);

        return $this->client->get($path, $query);
    }

    /**
     * {@inheritDoc}
     */
    public function list(string $path, array $query = []): array
    {
        $this->record('GET', $path, $query);

        return $this->client->list($path, $query);
    }

    /**
     * {@inheritDoc}
     */
    public function post(string $path, array $payload = []): mixed
    {
        $this->record('POST', $path, $payload);

        return $this->client->post($path, $payload);
    }

    /**
     * {@inheritDoc}
     */
    public function put(string $path, array $payload = []): mixed
    {
        $this->record('PUT', $path, $payload);

        return $this->client->put($path, $payload);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $path): mixed
    {
        $this->record('DELETE', $path, []);

        return $this->client->delete($path);
    }

    /**
     * Record one call.
     *
     * @param  array<string, mixed>  $data
     */
    protected function record(string $method, string $path, array $data): void
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'data' => $data];
    }
}
