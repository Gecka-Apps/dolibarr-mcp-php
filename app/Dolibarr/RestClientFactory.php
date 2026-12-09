<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\Factory as HttpFactory;
use SensitiveParameter;

/**
 * Builds REST clients against the configured Dolibarr instance.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class RestClientFactory implements DolibarrClientFactory
{
    /**
     * Create the factory.
     */
    public function __construct(
        protected HttpFactory $http,
        protected Settings $settings,
        protected Config $config,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @throws DolibarrApiException when no base URL is given and the server is not installed
     */
    public function forKey(#[SensitiveParameter] string $apiKey, ?string $baseUrl = null): DolibarrClient
    {
        $baseUrl ??= $this->settings->dolibarrUrl();

        if ($baseUrl === null || trim($baseUrl) === '') {
            throw new DolibarrApiException('The Dolibarr URL is not configured: the server is not installed yet.');
        }

        return new RestClient(
            $this->http,
            $baseUrl,
            $apiKey,
            timeout: (int) $this->config->get('dolibarr.http.timeout', 30),
            connectTimeout: (int) $this->config->get('dolibarr.http.connect_timeout', 10),
            retries: (int) $this->config->get('dolibarr.http.retries', 0),
            retryDelay: (int) $this->config->get('dolibarr.http.retry_delay', 500),
        );
    }

    /**
     * {@inheritDoc}
     *
     * @throws DolibarrApiException when the user has no stored key or the server is not installed
     */
    public function forUser(User $user): DolibarrClient
    {
        $apiKey = $user->api_key;

        if ($apiKey === null || $apiKey === '') {
            throw new DolibarrApiException("No Dolibarr API key is stored for user {$user->login}.");
        }

        return $this->forKey($apiKey);
    }
}
