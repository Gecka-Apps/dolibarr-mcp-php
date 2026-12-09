<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\StatusVersionResolver;
use App\Support\Settings;
use Tests\Feature\Mcp\Support\FakeDolibarrClient;

const VERSION_URL = 'https://erp.example.test/api/index.php';

/**
 * GET status answer of a Dolibarr in production.
 *
 * @return array<string, mixed>
 */
function statusAnswer(string $version): array
{
    return ['success' => ['code' => 200, 'dolibarr_version' => $version, 'access_locked' => '0']];
}

beforeEach(function () {
    app(Settings::class)->set(Settings::DOLIBARR_URL, VERSION_URL);
    $this->client = new FakeDolibarrClient();
    $this->resolver = app(VersionResolver::class);
});

it('is bound to the contract', function () {
    expect($this->resolver)->toBeInstanceOf(StatusVersionResolver::class);
});

it('reads the version from GET status and keeps it for the cache lifetime', function () {
    $this->client->respond('GET', 'status', statusAnswer('23.0.3'));

    expect((string) $this->resolver->resolve($this->client))->toBe('23.0.3')
        ->and((string) $this->resolver->resolve($this->client))->toBe('23.0.3')
        ->and($this->client->calls)->toBe([['method' => 'GET', 'path' => 'status', 'data' => []]]);
});

it('picks up an upgrade once the cached version expires', function () {
    $this->client->respond('GET', 'status', statusAnswer('23.0.3'));
    $this->resolver->resolve($this->client);

    $this->client->respond('GET', 'status', statusAnswer('24.0.0'));
    $this->travel(config('dolibarr.version.cache_ttl') - 1)->seconds();
    expect((string) $this->resolver->resolve($this->client))->toBe('23.0.3');

    $this->travel(2)->seconds();
    expect((string) $this->resolver->resolve($this->client))->toBe('24.0.0');
});

it('keeps one version per instance', function () {
    $this->client->respond('GET', 'status', statusAnswer('23.0.3'));
    $this->resolver->resolve($this->client);

    $this->client->respond('GET', 'status', statusAnswer('20.0.4'));

    expect((string) $this->resolver->resolve($this->client, 'https://other.example.test/api/index.php'))->toBe('20.0.4')
        ->and((string) $this->resolver->resolve($this->client))->toBe('23.0.3');
});

it('falls back to an unknown version when none was ever read, and retries later', function (mixed $answer) {
    $this->client->respond('GET', 'status', $answer);

    expect($this->resolver->resolve($this->client)->known())->toBeFalse()
        ->and($this->resolver->resolve($this->client)->known())->toBeFalse()
        ->and($this->client->calls)->toHaveCount(1);

    $this->client->respond('GET', 'status', statusAnswer('23.0.3'));
    $this->travel(config('dolibarr.version.retry_ttl') + 1)->seconds();

    expect((string) $this->resolver->resolve($this->client))->toBe('23.0.3');
})->with([
    'unreachable' => fn() => new DolibarrApiException('Connection refused'),
    'endpoint closed' => fn() => new DolibarrApiException('API is forbidden by API_ENDPOINT_RULES', 501),
    'no version' => [['success' => ['code' => 200]]],
    'not an object' => ['23.0.3'],
]);

it('falls back to the last version read when the read fails', function () {
    $this->client->respond('GET', 'status', statusAnswer('23.0.3'));
    $this->resolver->resolve($this->client);

    $this->client->respond('GET', 'status', new DolibarrApiException('Bad gateway', 502));
    $this->travel(config('dolibarr.version.cache_ttl') + 1)->seconds();

    expect((string) $this->resolver->resolve($this->client))->toBe('23.0.3');
});
