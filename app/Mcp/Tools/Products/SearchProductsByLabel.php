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
 * Finds products whose label contains a text.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_products_by_label')]
#[Description('Search products and services whose label (name) contains the given text, ignoring case and accents. Use it when you only know the human-readable name or part of it. The text is matched literally: % and _ are ordinary characters, while an apostrophe, a double quote, a parenthesis or a control character matches any single character. For a product code use search_products_by_ref or resolve_product_ref.')]
class SearchProductsByLabel extends DolibarrTool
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
     *
     * llx_product.label is 255 characters long.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->max(255)
                ->description('Text to find in the product label')
                ->required(),
            ...$this->listParameters($schema, 'product', 'products'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $criterion = $this->containsCriterion('t.label', $request->string('query')->trim()->toString());
        $products = $context->client->list('products', $this->searchQuery($request, 'product', $criterion));

        return $this->listResponse($request, 'product:standard', $products);
    }
}
