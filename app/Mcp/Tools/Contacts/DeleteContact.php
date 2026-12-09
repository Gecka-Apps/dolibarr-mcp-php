<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Contacts;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Deletes a contact.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_contact')]
#[Description('Permanently delete a contact. Its links to documents (as billing or shipping contact, for instance) are removed with it. Cannot be undone. Returns the ID and name of the deleted contact.')]
class DeleteContact extends DolibarrTool
{
    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Delete;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['societe.contact.supprimer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the contact to delete')->required(),
        ];
    }

    /**
     * Read the contact, so what was deleted can be told back, then delete
     * it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('contact_id');
        $contact = $context->client->get("contacts/{$id}");
        $context->client->delete("contacts/{$id}");

        return $this->json(['deleted' => array_intersect_key(is_array($contact) ? $contact : [], array_flip(['id', 'firstname', 'lastname']))]);
    }
}
