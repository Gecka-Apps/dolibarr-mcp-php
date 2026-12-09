<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Orders;

use App\Dolibarr\DolibarrDates;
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
 * Creates a draft customer order, without lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_order')]
#[Description('Create a draft customer order for a customer whose numeric ID you already know, and return its ID. The order has no lines: add them with add_order_line. This tool does not change existing orders.')]
class CreateOrder extends DolibarrTool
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
     */
    public function requiredRights(): array
    {
        return ['commande.creer'];
    }

    /**
     * {@inheritDoc}
     *
     * The customer reference is a varchar(255) column.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'socid' => $schema->integer()->min(1)->description('Numeric ID of the customer (third party) the order is for.')->required(),
            'date' => $schema->string()->format('date')->description('Order date, YYYY-MM-DD.')->required(),
            'delivery_date' => $schema->string()->format('date')->description('Planned delivery date, YYYY-MM-DD.'),
            'ref_client' => $schema->string()->max(255)->description('Reference of the order on the customer side (their purchase order number).'),
            'note_public' => $schema->string()->description('Note shown on the order document.'),
            'note_private' => $schema->string()->description('Internal note, not shown to the customer.'),
        ];
    }

    /**
     * Check the customer is visible to the caller, create the order and
     * return its identifier.
     *
     * Dolibarr checks access to the customer from 23.0.3 only.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $customer = $request->integer('socid');
        $this->requireVisibleThirdParty($context, $customer, '23.0.3');

        $dates = app(DolibarrDates::class);
        $payload = [
            'socid' => $customer,
            'date' => $dates->timestamp($request->string('date')->toString()),
        ];

        if ($request->filled('delivery_date')) {
            $payload['delivery_date'] = $dates->timestamp($request->string('delivery_date')->toString());
        }

        $payload += $request->all(['ref_client', 'note_public', 'note_private']);

        return $this->json(['id' => $this->createdId($context->client->post('orders', $payload))]);
    }
}
