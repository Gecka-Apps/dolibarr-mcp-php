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
 * Pages through the products of one product category.
 *
 * categories/{id}/objects is not used: it ignores the limit and the
 * properties, and loads every product of the category in full.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_products_by_category')]
#[Description('Get a paginated list of the products and services directly in one product category (not those of its subcategories). Use get_categories or search_categories with type product first to find the category ID.')]
class GetProductsByCategory extends DolibarrTool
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
     * The category is read first, which takes the category read right.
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
            'category_id' => $schema->integer()->min(1)->description('ID of a product category')->required(),
            ...$this->listParameters($schema, 'product', 'products'),
        ];
    }

    /**
     * Check that the category holds products, then list them.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('category_id');
        $category = $context->client->get("categories/{$id}");

        $type = is_array($category) ? $this->categoryDefinition()->typeName($category['type'] ?? null) : null;

        if ($type !== 'product') {
            return Response::error(sprintf('Category %d is a %s category, not a product category.', $id, $type ?? 'unknown'));
        }

        $query = $this->listQuery($request, 'product');
        $query['category'] = $id;

        return $this->listResponse($request, 'product', $context->client->list('products', $query));
    }
}
