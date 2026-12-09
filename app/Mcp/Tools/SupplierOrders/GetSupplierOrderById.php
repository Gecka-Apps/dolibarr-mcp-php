<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\SupplierOrders;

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
 * Reads one supplier order with its lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_supplier_order_by_id')]
#[Description('Get the details of exactly one supplier (purchase) order by numeric ID, including its lines. Use this only when you already know the internal Dolibarr order_id. Do not pass an order reference here.')]
class GetSupplierOrderById extends DolibarrTool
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
        return ['fournisseur.commande.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr supplier order ID.')
                ->required(),
            ...$this->detailParameters($schema, 'supplier_order'),
        ];
    }

    /**
     * Fetch the supplier order, which Dolibarr returns with its lines.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $order = $context->client->get("supplierorders/{$request->integer('order_id')}");
        $this->refuseUnknownFields($this->fields($request), [$order]);

        return $this->json($this->shaper()->shape('supplier_order:full', $order, $this->fields($request)));
    }
}
