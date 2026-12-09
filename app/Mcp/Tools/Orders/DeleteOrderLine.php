<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Orders;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Mcp\Tools\WorksOnDocuments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Deletes a line of a draft customer order.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_order_line')]
#[Description('Delete a line of a draft customer order. Returns the deleted line and the new totals of the order.')]
class DeleteOrderLine extends DolibarrTool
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
        return ['commande.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->description('Numeric ID of the draft order.')->required(),
            'line_id' => $schema->integer()->min(1)->description('Numeric ID of the line to delete, as get_order_by_id lists it.')->required(),
        ];
    }

    /**
     * Check the order is a draft holding the line, then delete it. Dolibarr
     * answers with the order as it reads it afterwards, which must no
     * longer hold the line.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $orderId = $request->integer('order_id');
        $lineId = $request->integer('line_id');
        $order = $this->fetchDocument($context, "orders/{$orderId}");
        $this->requireDraft($order, 'Order');
        $line = $this->documentLine($order, $lineId, 'Order');

        $result = $context->client->delete("orders/{$orderId}/lines/{$lineId}");
        $after = is_array($result) ? $result : [];

        if (array_filter($after['lines'] ?? [], fn(mixed $item): bool => is_array($item) && (int) ($item['id'] ?? $item['rowid'] ?? 0) === $lineId) !== []) {
            return Response::error("Dolibarr answered that the line {$lineId} was deleted, but the order still holds it: nothing was deleted.");
        }

        return $this->json([
            'deleted_line' => $this->shapeLine('order', $line),
            'order' => array_intersect_key($after, array_flip(['id', 'ref', 'status', 'total_ht', 'total_tva', 'total_ttc'])),
        ]);
    }
}
