<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Contracts;

use App\Dolibarr\Data\DolibarrVersion;

/**
 * Finds out which Dolibarr version an instance runs.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
interface VersionResolver
{
    /**
     * Version of the instance the client talks to. Never throws: a
     * version that cannot be read gives the last one known, or an unknown
     * version.
     *
     * @param  string|null  $baseUrl  API URL of the instance, the configured one by default
     */
    public function resolve(DolibarrClient $client, ?string $baseUrl = null): DolibarrVersion;
}
