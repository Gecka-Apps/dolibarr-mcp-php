<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Mcp\Support;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Data\DolibarrVersion;

/**
 * Version resolver answering a fixed version without calling Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class FakeVersionResolver implements VersionResolver
{
    /**
     * Answer this version.
     */
    public function __construct(public DolibarrVersion $version) {}

    /**
     * {@inheritDoc}
     */
    public function resolve(DolibarrClient $client, ?string $baseUrl = null): DolibarrVersion
    {
        return $this->version;
    }
}
