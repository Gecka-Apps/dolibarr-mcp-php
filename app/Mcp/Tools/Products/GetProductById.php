<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Products;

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
 * Reads one product or service.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_product_by_id')]
#[Description('Get the details of exactly one product or service by numeric ID. Use this only when you already know the internal Dolibarr product_id; do not pass a reference or a label here (use resolve_product_ref for a reference).')]
class GetProductById extends DolibarrTool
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
            'product_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr product ID (not the reference).')
                ->required(),
            ...$this->detailParameters($schema, 'product'),
        ];
    }

    /**
     * Fetch the product. The detail endpoint takes no "properties", so the
     * fields are selected here.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $product = $context->client->get("products/{$request->integer('product_id')}");
        $this->refuseUnknownFields($this->fields($request), [$product]);

        return $this->json($this->shaper()->shape('product:full', $product, $this->fields($request)));
    }
}
