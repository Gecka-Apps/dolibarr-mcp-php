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
 * Reads one Dolibarr user, reduced to its identity.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_user_by_id')]
#[Description('Get exactly one Dolibarr user by numeric ID, reduced to its identity: id, login, first and last name, professional email, status (1 active, 0 disabled) and admin flag. Use this only when you already know the internal Dolibarr user_id. Do not pass a login, email or name here.')]
class GetUserById extends DolibarrTool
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
            'user_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr user ID (not a login, not an email).')
                ->required(),
            'fields' => $this->userFieldsParameter($schema),
        ];
    }

    /**
     * Fetch the user and keep its identity, or the available fields asked
     * for.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $fields = $this->fields($request);
        $this->refuseUnavailableUserFields($fields);

        $user = $context->client->get("users/{$request->integer('user_id')}");
        $this->refuseUnknownFields($fields, [$user]);

        return $this->json($this->shaper()->shape('user:standard', $user, $fields));
    }
}
