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
 * Deletes a product or a service.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_product')]
#[Description('Permanently delete a product or service, with its prices and category links. Dolibarr refuses (HTTP 409) when the product is used in a document, stock movement or other record. Returns the reference and label of the deleted product. Cannot be undone.')]
class DeleteProduct extends DolibarrTool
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
     * The product is read first, which takes the read right.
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
            'product_id' => $schema->integer()->min(1)->description('ID of the product to delete')->required(),
        ];
    }

    /**
     * Read the product, so a missing one is reported as such and the
     * deleted one is named, then delete it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('product_id');
        $product = $context->client->get("products/{$id}");

        $context->client->delete("products/{$id}");

        return $this->json(['deleted' => [
            'id' => $id,
            'ref' => is_array($product) ? ($product['ref'] ?? null) : null,
            'label' => is_array($product) ? ($product['label'] ?? null) : null,
        ]]);
    }
}
