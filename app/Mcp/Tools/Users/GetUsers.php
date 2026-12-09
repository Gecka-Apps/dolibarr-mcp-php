<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Users;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the Dolibarr users, reduced to their identity.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_users')]
#[Description('Get an unfiltered paginated list of Dolibarr users (the accounts that log into Dolibarr, not customer contacts), reduced to their identity: id, login, first and last name, professional email, status (1 active, 0 disabled) and admin flag. It does not search by name, login or email.')]
class GetUsers extends DolibarrTool
{
    use RestrictsUserFields;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Read;
    }

    /**
     * {@inheritDoc}
     *
     * Dolibarr also lets administrators through, and grants them this
     * right.
     */
    public function requiredRights(): array
    {
        return ['user.user.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->listParameters($schema, 'user', 'users'),
            'fields' => $this->userFieldsParameter($schema),
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $this->refuseUnavailableUserFields($this->fields($request));

        return $this->listResponse($request, 'user', $context->client->list('users', $this->listQuery($request, 'user')));
    }
}
