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
 * Updates the label, description, selling price or status of a product.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_product')]
#[Description('Update the label, description, selling price excluding tax, or on sale / on purchase status of an existing product or service, and return it as stored. Only the given fields change. Dolibarr changes the price through this tool only when its product pricing rule is explicitly set to one price per product (or, from Dolibarr 23, to prices per customer); otherwise the other fields are saved and an error says the price was kept.')]
class UpdateProduct extends DolibarrTool
{
    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['label', 'description', 'status', 'status_buy'];

    /**
     * Most decimals Dolibarr keeps on a unit price.
     */
    private const int MAX_PRICE_DECIMALS = 8;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['produit.creer'];
    }

    /**
     * {@inheritDoc}
     *
     * Lengths are those of the llx_product columns.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->min(1)->description('ID of the product to update')->required(),
            'label' => $schema->string()->max(255)->description('Product name'),
            'description' => $schema->string()->description('Product description'),
            'price' => $schema->number()->min(0)->description('Selling price excluding tax'),
            'status' => $schema->integer()->enum([0, 1])->description('1 = on sale, 0 = not on sale'),
            'status_buy' => $schema->integer()->enum([0, 1])->description('1 = on purchase, 0 = not on purchase'),
        ];
    }

    /**
     * Send the given fields, then check that Dolibarr applied the price.
     *
     * The price base goes with the price: Dolibarr compares a product
     * priced including tax on its price including tax and would ignore the
     * new price otherwise.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->only(self::PASSTHROUGH);

        if (isset($payload['label'])) {
            $payload['label'] = trim((string) $payload['label']);
        }

        if ($request->filled('price')) {
            $payload += ['price' => $request->float('price'), 'price_base_type' => 'HT'];
        }

        if ($payload === []) {
            throw $this->nothingToChange('product_id');
        }

        $id = $request->integer('product_id');
        $product = $context->client->put("products/{$id}", $payload);

        if (! is_array($product)) {
            return Response::error("Dolibarr did not return product {$id} after the update.");
        }

        if (isset($payload['price']) && ! $this->stored($payload['price'], $product['price'] ?? null)) {
            $saved = array_diff(array_keys($payload), ['price', 'price_base_type']);

            return Response::error(sprintf(
                'Dolibarr kept the price of product %d at %s excluding tax%s: it changes prices through its API only when the product pricing rule of the instance is explicitly set to one price per product (or, from Dolibarr 23, to prices per customer).',
                $id,
                $product['price'] ?? 'null',
                $saved === [] ? '' : ' and saved ' . implode(', ', $saved),
            ));
        }

        return $this->json($this->shaper()->shape('product:standard', $product));
    }

    /**
     * Whether the stored price is the requested one, rounded to the
     * decimals of the instance, which vary with its currency and setup:
     * none for the CFP franc, often two, at most eight.
     */
    private function stored(float $requested, mixed $stored): bool
    {
        if (! is_numeric($stored)) {
            return false;
        }

        foreach (range(0, self::MAX_PRICE_DECIMALS) as $decimals) {
            if (abs(round($requested, $decimals) - (float) $stored) < 1e-9) {
                return true;
            }
        }

        return false;
    }
}
