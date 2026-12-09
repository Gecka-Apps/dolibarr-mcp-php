<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Contracts;

use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;

/**
 * Turns an API key into the Dolibarr user it belongs to.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
interface IdentityResolver
{
    /**
     * Identity and rights of the key's owner, from GET users/info.
     *
     * Results are cached for a short time. Pass $fresh to bypass the cache
     * when the answer gates a login or a permission change.
     *
     * @throws InvalidApiKeyException when Dolibarr rejects the key or the user is disabled
     * @throws IdentityForbiddenException when Dolibarr accepts the key but does not disclose its owner
     * @throws DolibarrApiException when Dolibarr cannot be reached or answers unexpectedly
     */
    public function resolve(string $apiKey, ?string $baseUrl = null, bool $fresh = false): DolibarrIdentity;

    /**
     * Drop the cached identity of a key.
     */
    public function forget(string $apiKey): void;
}
