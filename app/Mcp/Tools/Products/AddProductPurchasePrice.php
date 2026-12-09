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
 * Adds a supplier price to a product.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('add_product_purchase_price')]
#[Description('Add a supplier (purchase) price to a product or service and return its product_fourn_price_id. The supplier must be a third party flagged as supplier. buyprice is the price for qty units, in the company currency. An existing price of the same supplier, supplier reference and quantity is replaced; a supplier reference the supplier already uses for another product is refused by Dolibarr.')]
class AddProductPurchasePrice extends DolibarrTool
{
    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     *
     * The supplier is read first, which takes the third party read right.
     */
    public function requiredRights(): array
    {
        return ['produit.creer', 'societe.lire'];
    }

    /**
     * {@inheritDoc}
     *
     * llx_product_fournisseur_price.ref_fourn is 128 characters long.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'product_id' => $schema->integer()->min(1)->description('Product ID')->required(),
            'fourn_id' => $schema->integer()->min(1)->description('ID of the supplier third party')->required(),
            'buyprice' => $schema->number()->min(0)->description('Purchase price for qty units')->required(),
            'ref_fourn' => $schema->string()->max(128)->description("The supplier's reference (SKU) for this product")->required(),
            'tva_tx' => $schema->number()->min(0)->max(100)->description('VAT rate of the purchase in percent, e.g. 11')->required(),
            'qty' => $schema->number()->min(0.000001)->description('Minimum quantity this price applies to (default: 1)')->default(1),
            'price_base_type' => $schema->string()->enum(['HT', 'TTC'])->description('Whether price excludes (HT) or includes (TTC) tax (default: HT)')->default('HT'),
            'availability' => $schema->integer()->min(0)->description('ID of an availability delay of the Dolibarr dictionary (default: none)'),
        ];
    }

    /**
     * Check that the supplier is a supplier, then add the price.
     *
     * Dolibarr links the supplier to the product before it checks that the
     * supplier exists, leaving a stray row behind for a wrong id. With the
     * multicurrency module, it computes the purchase price from the price
     * in currency, which is therefore sent too, at rate 1.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $supplierId = $request->integer('fourn_id');
        $supplier = $context->client->get("thirdparties/{$supplierId}");

        if (! is_array($supplier) || (string) ($supplier['fournisseur'] ?? '0') !== '1') {
            return Response::error("Third party {$supplierId} is not a supplier.");
        }

        $base = $request->string('price_base_type', 'HT')->toString();
        $price = $request->float('buyprice');

        $id = $context->client->post("products/{$request->integer('product_id')}/purchase_prices", [
            'qty' => $request->float('qty', 1),
            'buyprice' => $price,
            'price_base_type' => $base,
            'fourn_id' => $supplierId,
            'availability' => $request->integer('availability'),
            'ref_fourn' => $request->string('ref_fourn')->trim()->toString(),
            'tva_tx' => $request->float('tva_tx'),
            'multicurrency_buyprice' => $price,
            'multicurrency_price_base_type' => $base,
            'multicurrency_tx' => 1,
        ]);

        return $this->json(['product_fourn_price_id' => $this->createdId($id)]);
    }
}
