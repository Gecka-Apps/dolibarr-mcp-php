<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\System;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Checks that Dolibarr answers the caller and tells which version it runs
 * and who the caller is.
 *
 * The version is the one GET status gives the caller: from 24.0.4 Dolibarr
 * tells a non-administrator the major version only, and the version the
 * server resolved may come from an administrator's key. The environment
 * and time zone of the server are left out.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_status')]
#[Description('Check the connection to Dolibarr: returns the Dolibarr version as Dolibarr discloses it to you, whether logins are locked to administrators (access_locked), and the Dolibarr user you act as (id, login, name, admin flag). Fails with an error when Dolibarr cannot be reached or refuses the API key.')]
class GetStatus extends DolibarrTool
{
    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Read;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * Ask Dolibarr for its status with the caller's key.
     *
     * @throws DolibarrApiException when the answer carries no status
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $answer = $context->client->get('status');
        $status = is_array($answer) && is_array($answer['success'] ?? null) ? $answer['success'] : null;

        if ($status === null) {
            throw new DolibarrApiException('GET status answered without a status.', 200);
        }

        return $this->json([
            'dolibarr_version' => $status['dolibarr_version'] ?? null,
            'access_locked' => $status['access_locked'] ?? null,
            'user' => [
                'id' => $context->identity->id,
                'login' => $context->identity->login,
                'name' => $context->identity->name,
                'admin' => $context->identity->admin,
            ],
        ]);
    }
}
