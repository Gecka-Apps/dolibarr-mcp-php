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
 * Adds a line to a draft customer order.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('add_order_line')]
#[Description('Add a line to a draft customer order and return the ID of the new line. The line is either a product or service of the catalogue (product_id) or a free line (description and product_type). Dolibarr computes the totals from quantity, unit price, discount and VAT rate.')]
class AddOrderLine extends DolibarrTool
{
    use WorksOnDocuments;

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
            'desc' => $schema->string()->description('Line description. Required for a free line, optional with product_id.'),
            'qty' => $schema->number()->description('Quantity.')->required(),
            'subprice' => $schema->number()->description('Unit price excluding tax.')->required(),
            'tva_tx' => $schema->number()->min(0)->max(100)->description('VAT rate in percent, e.g. 11 for 11 %. Dolibarr does not apply the rate of the product by itself.')->required(),
            'remise_percent' => $schema->number()->min(0)->max(100)->description('Discount in percent (default: none).'),
            'product_id' => $schema->integer()->min(1)->description('Numeric ID of a product or service of the catalogue. Its type then applies.'),
            'product_type' => $schema->integer()->enum([0, 1])->description('Type of a free line: 0 for a product, 1 for a service. Required without product_id, refused with it.'),
        ];
    }

    /**
     * Check the order is a draft and add the line after the others.
     *
     * Dolibarr refuses a line on an order that is not a draft without
     * saying why, and takes the type of a catalogue product from the
     * product itself.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if (($error = $this->lineRuleError($request->all())) !== null) {
            return Response::error($error);
        }

        $id = $request->integer('order_id');
        $order = $this->fetchDocument($context, "orders/{$id}");
        $this->requireDraft($order, 'Order');

        $payload = [
            'desc' => $request->string('desc')->toString(),
            'qty' => $request->float('qty'),
            'subprice' => $request->float('subprice'),
            'tva_tx' => $request->float('tva_tx'),
            'rang' => $this->nextLineRank($order),
        ];

        if ($request->filled('remise_percent')) {
            $payload['remise_percent'] = $request->float('remise_percent');
        }

        if ($request->filled('product_id')) {
            $payload['fk_product'] = $request->integer('product_id');
        } else {
            $payload['product_type'] = $request->integer('product_type');
        }

        $lineId = $this->createdId($context->client->post("orders/{$id}/lines", $payload));

        return $this->json(['order_id' => $id, 'line_id' => $lineId]);
    }
}
