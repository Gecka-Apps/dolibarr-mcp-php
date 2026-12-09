<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Contracts;

use App\Dolibarr\Exceptions\DolibarrApiException;

/**
 * Dolibarr REST API as seen by one user: every call carries that user's
 * API key, so Dolibarr applies that user's rights.
 *
 * Paths are relative to the API base URL and start without a slash
 * ("invoices", "thirdparties/12"). Responses are the decoded JSON body.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
interface DolibarrClient
{
    /**
     * @param  array<string, scalar|null>  $query
     *
     * @throws DolibarrApiException
     */
    public function get(string $path, array $query = []): mixed;

    /**
     * GET a list endpoint. Dolibarr list endpoints answer 404 when nothing
     * matches: that answer, like a body that is not an array, gives an
     * empty array.
     *
     * @param  array<string, scalar|null>  $query
     * @return array<mixed>
     *
     * @throws DolibarrApiException on any other failure
     */
    public function list(string $path, array $query = []): array;

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws DolibarrApiException
     */
    public function post(string $path, array $payload = []): mixed;

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws DolibarrApiException
     */
    public function put(string $path, array $payload = []): mixed;

    /**
     * @throws DolibarrApiException
     */
    public function delete(string $path): mixed;
}
