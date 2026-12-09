<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Users;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Creates an ordinary Dolibarr user from identity fields only.
 *
 * Dolibarr assigns to the new user whatever the payload names, and before
 * 23.0.2 its API does not check the admin flag on creation, leaving it to
 * the user model, so
 * the payload is built from a fixed list: no admin flag, entity, rights,
 * groups, supervisor, validators, linked third party, contact or member,
 * password or API key.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_user')]
#[Description('Create a Dolibarr user account (a person who logs into Dolibarr), active, without administrator status, rights, groups or password. Rights, groups and the password are set afterwards in Dolibarr; the user can also set a password through the forgotten password link when an email is given. Returns the new user ID.')]
class CreateUser extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['login', 'lastname', 'firstname', 'email', 'job'];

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
     *
     * Dolibarr before 22.0.5 checks a right that does not exist, so only
     * its administrators can create users.
     */
    public function authorizedFor(McpContext $context): bool
    {
        return parent::authorizedFor($context)
            && ($context->version->atLeast('22.0.5') || $context->identity->admin);
    }

    /**
     * {@inheritDoc}
     *
     * Lengths are those of the llx_user columns. The login refuses the
     * characters Dolibarr refuses and anything else outside letters,
     * digits, dots, dashes and underscores.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'login' => $schema->string()->max(50)->pattern('^[A-Za-z0-9._-]+$')->description('Login: letters, digits, dots, dashes and underscores')->required(),
            'lastname' => $schema->string()->max(50)->description('Last name')->required(),
            'firstname' => $schema->string()->max(50)->description('First name'),
            'email' => $schema->string()->max(255)->format('email')->description('Professional email address'),
            'job' => $schema->string()->max(128)->description('Job title'),
        ];
    }

    /**
     * Create the user and return the identifier Dolibarr assigns.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $result = $context->client->post('users', $request->all(self::PASSTHROUGH));

        return $this->json(['id' => $this->createdId($result)]);
    }
}
