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
 * Deletes one supplier price of a product.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_product_purchase_price')]
#[Description('Permanently delete one supplier (purchase) price of a product or service. price_id is the product_fourn_price_id given by get_product_purchase_prices, and must belong to that product. Returns the deleted price.')]
class DeleteProductPurchasePrice extends DolibarrTool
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
     *
     * Dolibarr checks the product delete right. The prices of the product
     * are read first, which takes the product read right.
     */
    public function requiredRights(): array
    {
        return ['produit.lire', 'produit.supprimer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->min(1)->description('Product ID')->required(),
            'price_id' => $schema->integer()->min(1)->description('product_fourn_price_id of the price to delete')->required(),
        ];
    }

    /**
     * Find the price among those of the product, then delete it.
     *
     * Dolibarr up to 24.0.1 deletes the price row of any id given through
     * any product, so the tool checks the product owns it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $productId = $request->integer('product_id');
        $priceId = $request->integer('price_id');

        $prices = $context->client->get("products/{$productId}/purchase_prices");
        $price = collect(is_array($prices) ? $prices : [])
            ->first(fn(mixed $entry): bool => is_array($entry) && (int) ($entry['product_fourn_price_id'] ?? 0) === $priceId);

        if ($price === null) {
            return Response::error("Product {$productId} has no purchase price {$priceId}.");
        }

        $result = $context->client->delete("products/{$productId}/purchase_prices/{$priceId}");

        if (is_numeric($result) && (int) $result < 0) {
            return Response::error("Dolibarr could not delete purchase price {$priceId}.");
        }

        return $this->json(['deleted' => $this->shaper()->shape('purchase_price', $price)]);
    }
}
