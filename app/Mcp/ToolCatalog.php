<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp;

use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Dolibarr\Exceptions\IdentityForbiddenException;
use App\Dolibarr\Exceptions\InvalidApiKeyException;
use App\Mcp\Servers\DolibarrServer;
use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\HttpTransport;

/**
 * The tools the MCP server lists to a user, outside an MCP request.
 *
 * The context is built from the key stored for the user, as for a caller
 * holding an access token, and the server answers from it the way it
 * answers tools/list: same tool instances, same registration checks.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class ToolCatalog
{
    /**
     * Create the catalog.
     */
    public function __construct(
        protected Container $app,
        protected IdentityResolver $identities,
        protected DolibarrClientFactory $clients,
        protected VersionResolver $versions,
    ) {}

    /**
     * Context of an MCP request made by the user with their stored key.
     *
     * The identity comes from the resolver cache when it holds one, and
     * the version never fails, as in the MCP authentication.
     *
     * @throws InvalidApiKeyException when no key is stored, Dolibarr rejects it or it belongs to another Dolibarr user
     * @throws IdentityForbiddenException when Dolibarr does not disclose the owner of the key
     * @throws DolibarrApiException when Dolibarr cannot be reached
     */
    public function contextFor(User $user): McpContext
    {
        if ($user->api_key === null) {
            throw new InvalidApiKeyException('No Dolibarr API key is stored for this user.', 401);
        }

        $identity = $this->identities->resolve($user->api_key);

        if ($identity->id !== $user->dolibarr_id) {
            throw new InvalidApiKeyException('The stored API key belongs to another Dolibarr user.', 401);
        }

        $client = $this->clients->forUser($user);

        return new McpContext($user, $identity, $client, $this->versions->resolve($client));
    }

    /**
     * Tools the server lists in the context, in its order.
     *
     * The context is bound only while the server filters its tools, and
     * whatever was bound before is put back.
     *
     * @return list<Tool>
     */
    public function listedFor(McpContext $context, Request $request): array
    {
        $previous = McpContext::current();
        $this->app->instance(McpContext::class, $context);

        try {
            $server = $this->app->make(DolibarrServer::class, ['transport' => new HttpTransport($request)]);
            $server->start();

            return $server->createContext()->tools()->values()->all();
        } finally {
            if ($previous === null) {
                $this->app->forgetInstance(McpContext::class);
            } else {
                $this->app->instance(McpContext::class, $previous);
            }
        }
    }
}
