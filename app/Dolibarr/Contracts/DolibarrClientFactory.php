<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Contracts;

use App\Models\User;

/**
 * Builds API clients bound to one credential.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
interface DolibarrClientFactory
{
    /**
     * Client for a raw API key. The base URL defaults to the configured
     * instance; the installation step passes the URL being validated.
     */
    public function forKey(string $apiKey, ?string $baseUrl = null): DolibarrClient;

    /**
     * Client acting as a local user, with the key stored for that user.
     */
    public function forUser(User $user): DolibarrClient;
}
