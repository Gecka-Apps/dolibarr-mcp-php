<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Products;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\Categories\NamesCategoryTypes;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the categories a product is linked to.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_product_categories')]
#[Description('Get the categories a product or service is directly linked to, each with its id, label, type and parent category id (fk_parent, 0 for a top-level category).')]
class GetProductCategories extends DolibarrTool
{
    use NamesCategoryTypes;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Read;
    }

    /**
     * {@inheritDoc}
     *
     * Dolibarr checks the category right alone and answers for any id;
     * the product is looked up first, which takes the product right.
     */
    public function requiredRights(): array
    {
        return ['produit.lire', 'categorie.lire'];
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
     * Check that the product exists, since Dolibarr answers an empty list
     * for a missing one, then list its categories.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('product_id');
        $found = $context->client->list('products', ['limit' => 1, 'properties' => 'id', 'sqlfilters' => "(t.rowid:=:{$id})"]);

        if ($found === []) {
            return Response::error("Product {$id} not found.");
        }

        $categories = array_values($context->client->list("products/{$id}/categories"));
        $shaped = $this->withTypeNames($this->shaper()->shape('category', $categories));

        return $this->json(['count' => count($shaped), 'items' => $shaped]);
    }
}
