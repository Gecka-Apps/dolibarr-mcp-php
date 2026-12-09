<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Orders;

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
 * Changes a line of a draft customer order.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_order_line')]
#[Description('Change a line of a draft customer order: description, quantity, unit price, VAT rate, discount, or the type of a free line. Fields not given keep their value; the product of a line cannot be changed (delete the line and add another). Returns the updated order with its lines.')]
class UpdateOrderLine extends DolibarrTool
{
    use WorksOnDocuments;

    /**
     * Fields of the line Dolibarr reads on a line update, each written back
     * as given: a field left out is cleared. Extra fields are left out on
     * purpose, Dolibarr keeping those it is not given.
     */
    private const array CARRIED = [
        'desc', 'subprice', 'qty', 'remise_percent', 'tva_tx', 'localtax1_tx', 'localtax2_tx',
        'info_bits', 'product_type', 'fk_parent_line', 'fk_fournprice', 'pa_ht', 'label',
        'special_code', 'fk_unit', 'multicurrency_subprice', 'ref_ext', 'rang', 'date_start', 'date_end',
    ];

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
        return ['commande.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->description('Numeric ID of the draft order.')->required(),
            'line_id' => $schema->integer()->min(1)->description('Numeric ID of the line, as get_order_by_id lists it.')->required(),
            'desc' => $schema->string()->description('New line description.'),
            'qty' => $schema->number()->description('New quantity.'),
            'subprice' => $schema->number()->description('New unit price excluding tax.'),
            'tva_tx' => $schema->number()->min(0)->max(100)->description('New VAT rate in percent.'),
            'remise_percent' => $schema->number()->min(0)->max(100)->description('New discount in percent, 0 for none.'),
            'product_type' => $schema->integer()->enum([0, 1])->description('New type of a free line: 0 for a product, 1 for a service. Refused on a line of a catalogue product.'),
        ];
    }

    /**
     * Read the order, check it is a draft holding the line, and send the
     * whole line with the changes applied.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $changes = array_filter(
            $request->all(['desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_type']),
            fn(mixed $value): bool => $value !== null,
        );

        if ($changes === []) {
            throw $this->nothingToChange('order_id', 'line_id');
        }

        $orderId = $request->integer('order_id');
        $lineId = $request->integer('line_id');
        $order = $this->fetchDocument($context, "orders/{$orderId}");
        $this->requireDraft($order, 'Order');
        $line = $this->documentLine($order, $lineId, 'Order');

        if (($refused = $this->productTypeChangeError($line, $lineId, $changes)) !== null) {
            return $refused;
        }

        $result = $context->client->put("orders/{$orderId}/lines/{$lineId}", $this->lineUpdatePayload($line, self::CARRIED, $changes));

        if (! is_array($result)) {
            return Response::error("Dolibarr did not update the line {$lineId} of the order {$orderId}.");
        }

        return $this->json($this->shaper()->shape('order:standard', $result));
    }
}
