<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Orders;

use App\Dolibarr\Entities\Order;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the customer orders of Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_orders')]
#[Description('Get a paginated list of customer orders from Dolibarr, optionally filtered by status and by customer. Use it for overviews and reporting, or to list the orders of one customer whose numeric ID you know. It does not search by reference.')]
class GetOrders extends DolibarrTool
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
        return ['commande.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->listParameters($schema, 'order', 'orders'),
            'status' => $schema->string()
                ->enum($this->entity('order')->statuses())
                ->description('Only orders of this status: draft, validated, in_process (shipment in process), closed (delivered), or cancelled. Default: every status.'),
            'socid' => $schema->integer()
                ->min(1)
                ->description('Only orders of this customer (numeric third party ID).'),
        ];
    }

    /**
     * Build the filters and fetch the page. The endpoint has no status
     * parameter, so the status becomes a criterion on a validated code.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $criteria = [];

        if ($request->filled('status')) {
            $criteria[] = $this->statusCriterion(Order::STATUS_CODES, $request->string('status')->toString());
        }

        if ($request->filled('socid')) {
            $criteria[] = $this->thirdPartyCriterion($request->integer('socid'));
        }

        $query = $this->withCriteria($this->listQuery($request, 'order'), $criteria);

        return $this->listResponse($request, 'order', $context->client->list('orders', $query));
    }
}
