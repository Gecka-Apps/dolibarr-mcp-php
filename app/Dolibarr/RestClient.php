<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Exceptions\DolibarrApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use SensitiveParameter;
use Throwable;

/**
 * Dolibarr REST API client on the Laravel HTTP client, authenticated by the
 * DOLAPIKEY header.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class RestClient implements DolibarrClient
{
    /** Statuses a reverse proxy answers with while Dolibarr is briefly unavailable. */
    protected const array RETRYABLE_STATUSES = [502, 503, 504];

    /** Longest reason an exception carries, in characters. */
    protected const int REASON_LENGTH = 300;

    /**
     * @param  string  $baseUrl  API root, ending in /api/index.php or a rewritten /api
     * @param  int  $timeout  Total request timeout, in seconds
     * @param  int  $connectTimeout  Connection timeout, in seconds
     * @param  int  $retries  Extra attempts for a GET answered with a gateway error
     * @param  int  $retryDelay  Wait before the first retry, in milliseconds, doubled afterwards
     */
    public function __construct(
        protected HttpFactory $http,
        protected string $baseUrl,
        #[SensitiveParameter]
        protected string $apiKey,
        protected int $timeout = 30,
        protected int $connectTimeout = 10,
        protected int $retries = 0,
        protected int $retryDelay = 500,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function get(string $path, array $query = []): mixed
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * {@inheritDoc}
     */
    public function list(string $path, array $query = []): array
    {
        try {
            $items = $this->get($path, $query);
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
        return $this->send('POST', $path, payload: $payload);
    }

    /**
     * {@inheritDoc}
     */
    public function put(string $path, array $payload = []): mixed
    {
        return $this->send('PUT', $path, payload: $payload);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $path): mixed
    {
        return $this->send('DELETE', $path);
    }

    /**
     * Send a request and return the decoded body.
     *
     * Null query values are left out. An empty payload sends no body at
     * all, which is what Dolibarr action endpoints (validate, settodraft)
     * expect.
     *
     * Redirects are not followed, so the key never reaches a host other
     * than the configured one: a redirect is an error naming its target.
     * A successful answer must be JSON or empty.
     *
     * Whatever the server sends back can quote the key it was given, so
     * the key is masked in every exception message and reason.
     *
     * @param  array<string, scalar|null>  $query
     * @param  array<string, mixed>  $payload
     *
     * @throws DolibarrApiException
     */
    protected function send(string $method, string $path, array $query = [], array $payload = []): mixed
    {
        $options = [];

        $query = array_filter($query, fn(mixed $value): bool => $value !== null);
        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($payload !== []) {
            $options['json'] = $payload;
        }

        try {
            $response = $this->request()->send($method, $this->url($path), $options);
        } catch (ConnectionException $e) {
            throw new DolibarrApiException('Dolibarr cannot be reached: ' . $this->redact($e->getMessage()), 0, $this->plain($e->getMessage()));
        }

        // Dolibarr answers 304, which carries no body, when a write ends
        // without changing anything.
        if ($response->status() === 304) {
            throw new DolibarrApiException("Dolibarr changed nothing on {$method} {$path} (HTTP 304).", 304);
        }

        if ($response->redirect()) {
            throw $this->redirected($response);
        }

        if ($response->failed()) {
            throw $this->failure($method, $path, $response, $this->decode($response->body()));
        }

        if ($response->body() === '') {
            return [];
        }

        try {
            return json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $type = $this->plain($response->header('Content-Type') ?: 'no content type');

            throw new DolibarrApiException(
                "Dolibarr answered {$method} {$path} with a body that is not JSON ({$type}): the URL does not lead to the Dolibarr REST API, or a proxy answered in its place.",
                $response->status(),
                __('the answer is not JSON (:type), so the address does not lead to the Dolibarr REST API, or a proxy answers in its place.', ['type' => $type]),
            );
        }
    }

    /**
     * Request carrying the key, the JSON headers, the timeouts and the
     * retry policy.
     */
    protected function request(): PendingRequest
    {
        $request = $this->http
            ->withHeaders(['DOLAPIKEY' => $this->apiKey])
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout);

        if ($this->retries > 0) {
            $request->retry(
                $this->retries + 1,
                fn(int $attempt): int => $this->retryDelay * 2 ** ($attempt - 1),
                fn(Throwable $e, PendingRequest $request, ?string $method): bool => $method === 'GET'
                    && $e instanceof RequestException
                    && in_array($e->response->status(), self::RETRYABLE_STATUSES, true),
                throw: false,
            );
        }

        return $request;
    }

    /**
     * Absolute URL of an API path. The base URL is used as configured,
     * whether it ends in /api/index.php or in a rewritten /api.
     */
    protected function url(string $path): string
    {
        return rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
    }

    /**
     * Decoded error body, or null when it is empty or not JSON.
     */
    protected function decode(string $body): mixed
    {
        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Exception for a redirect, naming its target so the URL can be
     * corrected.
     */
    protected function redirected(Response $response): DolibarrApiException
    {
        $status = $response->status();
        $location = $this->plain($response->header('Location'));

        return $location === ''
            ? new DolibarrApiException(
                "The Dolibarr URL redirects (HTTP {$status}) without giving a target. Configure the final API URL instead.",
                $status,
                __('it redirects without giving a target. Enter the final address instead.'),
            )
            : new DolibarrApiException(
                "The Dolibarr URL redirects (HTTP {$status}) to {$location}. Configure the final API URL instead.",
                $status,
                __('it redirects to :location. Enter the final address instead.', ['location' => $location]),
            );
    }

    /**
     * Exception for an error response, carrying the message Dolibarr gave
     * when it gave one.
     */
    protected function failure(string $method, string $path, Response $response, mixed $body): DolibarrApiException
    {
        $status = $response->status();

        if ($status >= 500) {
            Log::error('Dolibarr API server error', [
                'method' => $method,
                'path' => $path,
                'status' => $status,
                'body' => Str::limit($this->redact($response->body()), 500),
            ]);
        }

        $remote = $this->errorMessage($body) ?? $this->textMessage($response->body());

        if ($remote !== null) {
            $reason = $this->plain($remote);

            return new DolibarrApiException($this->redact($remote), $status, $reason === '' ? null : $reason);
        }

        return new DolibarrApiException(match (true) {
            $status === 400 => 'Validation failed',
            $status >= 500 => "An unexpected error occurred while processing {$path}",
            default => "HTTP {$status}: {$response->reason()}",
        }, $status);
    }

    /**
     * Message of a Dolibarr error body: {"error": {"code": .., "message": ..}},
     * or a top-level "message" or string "error".
     */
    protected function errorMessage(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }

        $candidates = [
            is_array($body['error'] ?? null) ? ($body['error']['message'] ?? null) : null,
            $body['message'] ?? null,
            $body['error'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * An error body that is a bare line of text, such as Dolibarr's "API
     * not found", rather than a page. Null for an empty body or markup.
     */
    protected function textMessage(string $body): ?string
    {
        $body = trim($body);

        return $body === '' || str_contains($body, '<') ? null : Str::limit($body, 500);
    }

    /**
     * Text from the server reduced to one line of plain text, key masked,
     * cut to the reason length.
     */
    protected function plain(string $text): string
    {
        $text = preg_replace('/[\p{C}\s]+/u', ' ', strip_tags(mb_scrub($text, 'UTF-8'))) ?? '';

        return Str::limit(trim($this->redact($text)), self::REASON_LENGTH);
    }

    /**
     * Text with the API key masked, as sent and URL-encoded.
     */
    protected function redact(string $text): string
    {
        if ($this->apiKey === '') {
            return $text;
        }

        return str_replace(array_unique([$this->apiKey, rawurlencode($this->apiKey), urlencode($this->apiKey)]), '[API key]', $text);
    }
}
