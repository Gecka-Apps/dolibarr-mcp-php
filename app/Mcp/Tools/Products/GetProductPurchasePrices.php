<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Products;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the supplier prices of a product.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_product_purchase_prices')]
#[Description('List the supplier (purchase) prices of a product or service: one entry per supplier, supplier reference and minimum quantity, identified by product_fourn_price_id. fourn_price is the price for fourn_qty units excluding tax, fourn_unitprice the price of one unit.')]
class GetProductPurchasePrices extends DolibarrTool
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
        return ['produit.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->min(1)->description('Product ID')->required(),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $prices = $context->client->get("products/{$request->integer('product_id')}/purchase_prices");
        $prices = is_array($prices) ? array_values($prices) : [];
        $shaped = $this->shaper()->shape('purchase_price', $prices);

        return $this->json(['count' => count($shaped), 'items' => $shaped]);
    }
}
