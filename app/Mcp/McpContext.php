<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp;

use App\Dolibarr\Contracts\DolibarrClient;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Data\DolibarrVersion;
use App\Models\User;
use Illuminate\Container\Container;

/**
 * The authenticated caller of one MCP request: local user, Dolibarr
 * identity, an API client carrying that user's key, and the version of
 * the Dolibarr instance.
 *
 * The authentication middleware binds it into the container for the
 * duration of the request only.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final readonly class McpContext
{
    /**
     * Create the context of an authenticated request.
     */
    public function __construct(
        public User $user,
        public DolibarrIdentity $identity,
        public DolibarrClient $client,
        public DolibarrVersion $version = new DolibarrVersion(),
    ) {}

    /**
     * Context of the request being served, or null outside an
     * authenticated MCP request.
     */
    public static function current(): ?self
    {
        $container = Container::getInstance();

        return $container->bound(self::class) ? $container->make(self::class) : null;
    }
}
