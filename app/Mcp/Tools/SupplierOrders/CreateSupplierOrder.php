<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\SupplierOrders;

use App\Dolibarr\DolibarrDates;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Mcp\Tools\WorksOnDocuments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Creates a draft supplier order, with its lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_supplier_order')]
#[Description('Create a draft supplier (purchase) order for a supplier whose numeric ID you already know, with its lines, and return its ID. Each line is either a product or service of the catalogue (product_id) or a free line (description and product_type). Dolibarr computes the totals.')]
class CreateSupplierOrder extends DolibarrTool
{
    use WorksOnDocuments;

    /**
     * Largest number of lines in one order.
     */
    private const int MAX_LINES = 100;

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
     * Dolibarr also accepts supplier_order.creer, the right of the new
     * supplier module, which the other supplier order endpoints ignore.
     */
    public function requiredRights(): array
    {
        return ['fournisseur.commande.creer'];
    }

    /**
     * {@inheritDoc}
     *
     * The supplier references are varchar(255) on the order and
     * varchar(128) on a line.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'socid' => $schema->integer()->min(1)->description('Numeric ID of the supplier (third party) the order is placed with.')->required(),
            'ref_supplier' => $schema->string()->max(255)->description('Reference of the order on the supplier side.'),
            'delivery_date' => $schema->string()->format('date')->description('Planned delivery date, YYYY-MM-DD.'),
            'note_public' => $schema->string()->description('Note shown on the order document.'),
            'note_private' => $schema->string()->description('Internal note, not shown to the supplier.'),
            'lines' => $schema->array()
                ->max(self::MAX_LINES)
                ->items($schema->object([
                    'desc' => $schema->string()->description('Line description. Required for a free line, optional with product_id.'),
                    'qty' => $schema->number()->description('Quantity.')->required(),
                    'subprice' => $schema->number()->description('Unit price excluding tax.')->required(),
                    'tva_tx' => $schema->number()->min(0)->max(100)->description('VAT rate in percent.')->required(),
                    'product_type' => $schema->integer()->enum([0, 1])->description('Type of a free line: 0 for a product, 1 for a service. Required without product_id, refused with it.'),
                    'product_id' => $schema->integer()->min(1)->description('Numeric ID of a product or service of the catalogue. Its type then applies.'),
                    'remise_percent' => $schema->number()->min(0)->max(100)->description('Discount in percent (default: none).'),
                    'ref_supplier' => $schema->string()->max(128)->description('Reference of the product at the supplier.'),
                ])->withoutAdditionalProperties())
                ->description(sprintf('Order lines, at most %d. Default: none.', self::MAX_LINES)),
        ];
    }

    /**
     * Check the supplier is visible to the caller, create the order and
     * return its identifier.
     *
     * Dolibarr checks access to the supplier in no supported version, so
     * the check is made here for a user restricted to their own third
     * parties. It stores the type of a line as given, 0 by default, even
     * for a catalogue product, so the type of each named product is read
     * and sent. The supplier reference of a line goes under both names
     * Dolibarr has read it from: ref_fourn up to 22, ref_supplier from 23.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $arguments = array_values($request->array('lines'));

        if (($refused = $this->inlineLinesError($arguments)) !== null) {
            return $refused;
        }

        $supplier = $request->integer('socid');
        $this->requireVisibleThirdParty($context, $supplier);

        $types = [];
        $lines = [];

        foreach ($arguments as $line) {
            $product = isset($line['product_id']) ? (int) $line['product_id'] : null;

            if ($product !== null) {
                $types[$product] ??= $this->productType($context, $product);
            }

            $lines[] = array_filter([
                'desc' => $line['desc'] ?? '',
                'qty' => $line['qty'],
                'subprice' => $line['subprice'],
                'tva_tx' => $line['tva_tx'],
                'product_type' => $product === null ? $line['product_type'] : $types[$product],
                'fk_product' => $product,
                'remise_percent' => $line['remise_percent'] ?? null,
                'ref_supplier' => $line['ref_supplier'] ?? null,
                'ref_fourn' => $line['ref_supplier'] ?? null,
            ], fn(mixed $value): bool => $value !== null);
        }

        $payload = ['socid' => $supplier, ...$request->all(['ref_supplier', 'note_public', 'note_private'])];

        if ($request->filled('delivery_date')) {
            $payload['delivery_date'] = app(DolibarrDates::class)->timestamp($request->string('delivery_date')->toString());
        }

        if ($lines !== []) {
            $payload['lines'] = $this->withInlineRanks($lines);
        }

        return $this->json(['id' => $this->createdId($context->client->post('supplierorders', $payload))]);
    }
}
