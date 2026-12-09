<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Reads the latest release of the repository from the GitHub REST API and
 * downloads its files, anonymously.
 *
 * Every request carries the headers given to the constructor and nothing
 * else that identifies the site.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ReleaseSource
{
    /**
     * Create the source.
     *
     * @param  string  $apiUrl  base URL of the REST API, without trailing slash
     * @param  string  $repository  "owner/name"
     * @param  array<string, string>  $headers  sent with every request
     */
    public function __construct(
        protected HttpFactory $http,
        protected string $apiUrl,
        protected string $repository,
        protected array $headers,
    ) {}

    /**
     * The latest published release, drafts and pre-releases excluded.
     *
     * @throws ReleaseSourceException
     */
    public function latest(): AvailableRelease
    {
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $this->repository) !== 1) {
            throw new ReleaseSourceException(ReleaseSourceException::INVALID, "the repository \"{$this->repository}\" is not owner/name");
        }

        $response = $this->send(fn(): Response => $this->request(30)
            ->accept('application/vnd.github+json')
            ->get("{$this->apiUrl}/repos/{$this->repository}/releases/latest"));

        if ($response->status() === 404) {
            throw new ReleaseSourceException(ReleaseSourceException::NO_RELEASE);
        }

        if ($response->status() !== 200) {
            throw $this->failure($response);
        }

        $data = $response->json();
        $release = is_array($data) ? AvailableRelease::fromGitHub($data, $this->allowsHttp()) : null;

        return $release ?? throw new ReleaseSourceException(ReleaseSourceException::INVALID, 'not a release with a zip of this software');
    }

    /**
     * Download a small file whole, such as a signature.
     *
     * @throws ReleaseSourceException when the answer fails or exceeds the bound
     */
    public function fetch(string $url, int $maxBytes): string
    {
        $response = $this->send(fn(): Response => $this->request(30)->get($url));

        if ($response->status() !== 200) {
            throw $this->failure($response);
        }

        $body = $response->body();

        if (strlen($body) > $maxBytes) {
            throw new ReleaseSourceException(ReleaseSourceException::INVALID, "{$url} is larger than {$maxBytes} bytes");
        }

        return $body;
    }

    /**
     * Download bytes $from to $to of a file, both inclusive.
     *
     * A server that ignores the Range header sends the whole file instead,
     * which the second element of the result tells.
     *
     * @return array{string, bool} the bytes, and whether they are the requested range alone
     *
     * @throws ReleaseSourceException
     */
    public function range(string $url, int $from, int $to, int $timeout): array
    {
        $response = $this->send(fn(): Response => $this->request($timeout)
            ->withHeaders(['Range' => "bytes={$from}-{$to}"])
            ->get($url));

        if ($response->status() === 200) {
            return [$response->body(), false];
        }

        if ($response->status() !== 206) {
            throw $this->failure($response);
        }

        if (preg_match('#^bytes (\d+)-(\d+)/(\d+|\*)$#', $response->header('Content-Range'), $match) !== 1 || (int) $match[1] !== $from) {
            throw new ReleaseSourceException(ReleaseSourceException::INVALID, "{$url} answered another range than bytes {$from}-{$to}");
        }

        return [$response->body(), true];
    }

    /**
     * Whether the source itself is reached over plain http, which then
     * also allows its download addresses to be.
     */
    protected function allowsHttp(): bool
    {
        return str_starts_with(strtolower($this->apiUrl), 'http://');
    }

    /**
     * Request with the constructor headers and the timeouts.
     */
    protected function request(int $timeout): PendingRequest
    {
        return $this->http
            ->withHeaders($this->headers)
            ->connectTimeout(10)
            ->timeout($timeout);
    }

    /**
     * Send a request, a failed connection becoming a source exception.
     *
     * @param  Closure(): Response  $send
     */
    protected function send(Closure $send): Response
    {
        try {
            return $send();
        } catch (ConnectionException $e) {
            throw new ReleaseSourceException(ReleaseSourceException::UNREACHABLE, $e->getMessage());
        }
    }

    /**
     * Exception for an answer that is not a success.
     */
    protected function failure(Response $response): ReleaseSourceException
    {
        $status = $response->status();
        $exhausted = $response->header('X-RateLimit-Remaining') === '0';

        return match (true) {
            $status === 429, $status === 403 && $exhausted => new ReleaseSourceException(ReleaseSourceException::RATE_LIMITED),
            $status >= 500 => new ReleaseSourceException(ReleaseSourceException::UNREACHABLE, "HTTP {$status}"),
            default => new ReleaseSourceException(ReleaseSourceException::INVALID, "HTTP {$status}"),
        };
    }
}
