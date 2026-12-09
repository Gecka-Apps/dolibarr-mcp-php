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
 * Reads one contact.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_contact_by_id')]
#[Description('Get the details of exactly one contact by numeric ID. Use this only when you already know the internal Dolibarr contact_id. Do not pass a name or an email here.')]
class GetContactById extends DolibarrTool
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
        return ['societe.contact.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr contact ID.')
                ->required(),
            ...$this->detailParameters($schema, 'contact'),
        ];
    }

    /**
     * Fetch the contact. The endpoint has no "properties" parameter, so
     * the fields are kept here.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $contact = $context->client->get("contacts/{$request->integer('contact_id')}");
        $this->refuseUnknownFields($this->fields($request), [$contact]);

        return $this->json($this->shaper()->shape('contact:full', $contact, $this->fields($request)));
    }
}
