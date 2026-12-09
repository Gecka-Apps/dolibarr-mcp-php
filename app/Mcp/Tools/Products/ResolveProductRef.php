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
 * Maps an exact product reference to the product.
 *
 * products/ref/{ref} is not used: the reference would travel in the URL
 * path, where Dolibarr refuses quotes, parentheses and percent signs, the
 * web server refuses an encoded slash, and ".." resolves to the products
 * list itself.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('resolve_product_ref')]
#[Description('Resolve an exact product reference (ref) to a single product or service, ignoring case. Use it when the exact reference is known and you need a deterministic mapping to the product ID, for example before creating an order or an invoice. Returns {"status":"ok","product":{...}}, {"status":"not_found"}, or {"status":"ambiguous","products":[...]} when several products of the visible entities share the reference. Not a fuzzy search: use search_products_by_ref or search_products_by_label for that.')]
class ResolveProductRef extends DolibarrTool
{
    /**
     * Rows fetched for one reference. Beyond the exact match, the
     * criterion also matches the references that differ from it only
     * where it had a quote or a parenthesis.
     */
    private const CANDIDATES = 25;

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
            'ref' => $schema->string()
                ->max(128)
                ->description('Exact product reference')
                ->required(),
        ];
    }

    /**
     * Fetch the products the reference matches and keep those whose
     * reference is the same, case aside.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $ref = $request->string('ref')->trim()->toString();

        $candidates = $context->client->list('products', [
            'limit' => self::CANDIDATES,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'properties' => $this->shaper()->properties('product:standard'),
            'sqlfilters' => $this->equalsCriterion('t.ref', $ref),
        ]);

        $matches = array_values(array_filter(
            $candidates,
            fn(mixed $product): bool => is_array($product) && mb_strtolower((string) ($product['ref'] ?? '')) === mb_strtolower($ref),
        ));
        $matches = $this->shaper()->shape('product:standard', $matches);

        return $this->json(match (count($matches)) {
            0 => ['status' => 'not_found', 'message' => "No product has the reference '{$ref}'."],
            1 => ['status' => 'ok', 'product' => $matches[0]],
            default => ['status' => 'ambiguous', 'message' => "Several products have the reference '{$ref}'.", 'products' => $matches],
        });
    }
}
