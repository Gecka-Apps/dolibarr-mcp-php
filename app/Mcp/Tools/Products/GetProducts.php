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
 * Pages through the products and services of Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_products')]
#[Description('Get an unfiltered paginated list of products and services, for browsing or bulk inspection. Do not use it to look a product up: search_products_by_ref, search_products_by_label and resolve_product_ref return far smaller results. In the results, type is 0 for a product and 1 for a service, status 1 means on sale and status_buy 1 on purchase.')]
class GetProducts extends DolibarrTool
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
        return $this->listParameters($schema, 'product', 'products');
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $products = $context->client->list('products', $this->listQuery($request, 'product'));

        return $this->listResponse($request, 'product', $products);
    }
}
