<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Contacts;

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
 * Changes the given fields of a contact, leaving the others as they are.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_contact')]
#[Description('Update an existing contact: only the fields given are changed. Returns the contact as stored afterwards.')]
class UpdateContact extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const PASSTHROUGH = ['lastname', 'firstname', 'email', 'phone_pro', 'phone_mobile'];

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
            'contact_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the contact to update')->required(),
            'lastname' => $schema->string()->max(50)->description('Last name'),
            'firstname' => $schema->string()->max(50)->description('First name'),
            'email' => $schema->string()->max(255)->format('email')->description('Email address'),
            'phone_pro' => $schema->string()->max(30)->description('Professional phone number'),
            'phone_mobile' => $schema->string()->max(30)->description('Mobile phone number'),
        ];
    }

    /**
     * Send the given fields and return the contact Dolibarr answers with.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);

        if ($payload === []) {
            throw $this->nothingToChange('contact_id');
        }

        if (isset($payload['lastname']) && trim($payload['lastname']) === '') {
            throw ValidationException::withMessages(['lastname' => 'The last name cannot be blank.']);
        }

        $contact = $context->client->put("contacts/{$request->integer('contact_id')}", $payload);

        return $this->json($this->shaper()->shape('contact:standard', $contact));
    }
}
