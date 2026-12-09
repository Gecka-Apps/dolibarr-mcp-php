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
 * Changes the name and job title of a Dolibarr user.
 *
 * The payload is built from a fixed list. Beyond the fields that grant
 * privileges (admin flag, entity, rights, groups, supervisor, validators,
 * linked third party, contact or member, status), the login and the email
 * stay out: whoever changes the email of an account can reset its
 * password.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_user')]
#[Description('Change the last name, first name or job title of a Dolibarr user. The login, email, status, administrator flag, rights and groups cannot be changed here. Returns the identity of the updated user.')]
class UpdateUser extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['lastname', 'firstname', 'job'];

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['user.user.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->integer()->min(1)->description('Numeric Dolibarr user ID')->required(),
            'lastname' => $schema->string()->max(50)->description('Last name'),
            'firstname' => $schema->string()->max(50)->description('First name'),
            'job' => $schema->string()->max(128)->description('Job title'),
        ];
    }

    /**
     * Send the changes and return the identity Dolibarr answers with.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);

        if ($payload === []) {
            throw $this->nothingToChange('user_id');
        }

        $user = $context->client->put("users/{$request->integer('user_id')}", $payload);

        return $this->json($this->shaper()->shape('user:standard', $user));
    }
}
