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
 * Finds products whose reference starts with a text.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_products_by_ref')]
#[Description('Search products and services whose reference (product code) starts with the given text, ignoring case. Use it when a reference, or its beginning, appears in the text but may be incomplete. The text is matched literally: % and _ are ordinary characters, while an apostrophe, a double quote, a parenthesis or a control character matches any single character. For an exact reference use resolve_product_ref; for words of the product name use search_products_by_label.')]
class SearchProductsByRef extends DolibarrTool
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
     * llx_product.ref is 128 characters long.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ref_prefix' => $schema->string()
                ->max(128)
                ->description('Beginning of the product reference')
                ->required(),
            ...$this->listParameters($schema, 'product', 'products'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $criterion = $this->startsWithCriterion('t.ref', $request->string('ref_prefix')->trim()->toString());
        $products = $context->client->list('products', $this->searchQuery($request, 'product', $criterion));

        return $this->listResponse($request, 'product:standard', $products);
    }
}
