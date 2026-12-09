<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Customers;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Deletes a third party.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_customer')]
#[Description('Permanently delete a customer/third party, with its contacts and bank accounts. Dolibarr refuses (HTTP 409) when the third party is used by a document such as an invoice, an order or a proposal. Cannot be undone. Returns the ID and name of the deleted third party.')]
class DeleteCustomer extends DolibarrTool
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
        return ['societe.supprimer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'customer_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the third party to delete')->required(),
        ];
    }

    /**
     * Read the third party, so what was deleted can be told back, then
     * delete it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('customer_id');
        $customer = $context->client->get("thirdparties/{$id}");
        $context->client->delete("thirdparties/{$id}");

        return $this->json(['deleted' => array_intersect_key(is_array($customer) ? $customer : [], array_flip(['id', 'name']))]);
    }
}
