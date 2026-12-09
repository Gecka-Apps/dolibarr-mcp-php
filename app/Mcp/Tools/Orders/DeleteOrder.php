<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Orders;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Mcp\Tools\WorksOnDocuments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Deletes a customer order.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_order')]
#[Description('Permanently delete a customer order and its lines, whatever its status. Dolibarr does not keep a copy. Returns the reference, customer and status of the deleted order.')]
class DeleteOrder extends DolibarrTool
{
    use WorksOnDocuments;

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
        return ['commande.supprimer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->description('Numeric ID of the order to delete.')->required(),
        ];
    }

    /**
     * Read the order, so what was deleted can be told back, then delete it
     * and check it is gone.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('order_id');
        $order = $this->fetchDocument($context, "orders/{$id}");
        $this->deleteAndConfirm($context, "orders/{$id}", "order {$id}");

        return $this->json(['deleted' => $this->deletedDocument($order)]);
    }
}
