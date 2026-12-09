<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Contacts;

use App\Dolibarr\Exceptions\DolibarrApiException;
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
 * Creates a contact, attached to a third party or not.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_contact')]
#[Description('Create a new contact, attached to a third party when socid is given. Returns the ID of the new contact.')]
class CreateContact extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const PASSTHROUGH = ['lastname', 'firstname', 'email', 'phone_pro', 'phone_mobile', 'socid'];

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
        return ['societe.contact.creer'];
    }

    /**
     * {@inheritDoc}
     *
     * Lengths are those of the llx_socpeople columns.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lastname' => $schema->string()->max(50)->description('Last name, or the name of the address or department when the contact is not a person')->required(),
            'firstname' => $schema->string()->max(50)->description('First name'),
            'email' => $schema->string()->max(255)->format('email')->description('Email address'),
            'phone_pro' => $schema->string()->max(30)->description('Professional phone number'),
            'phone_mobile' => $schema->string()->max(30)->description('Mobile phone number'),
            'socid' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the third party the contact belongs to'),
        ];
    }

    /**
     * Create the contact and return the identifier Dolibarr assigns.
     *
     * Dolibarr checks that the caller may see the third party the contact
     * is attached to from 23 only.
     *
     * @throws DolibarrApiException
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);

        if (isset($payload['socid'])) {
            $this->requireVisibleThirdParty($context, (int) $payload['socid'], '23');
        }

        return $this->json(['id' => $this->createdId($context->client->post('contacts', $payload))]);
    }
}
