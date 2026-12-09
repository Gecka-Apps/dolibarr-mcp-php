<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the active payment modes usable for customer payments.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_payment_modes')]
#[Description('List the active payment modes for customer payments (transfer, cheque, card, cash...), with their id, code and label. Use it to choose the payment_mode_id of add_payment_to_invoice.')]
class GetPaymentModes extends InvoiceTool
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
     *
     * Dolibarr opens the dictionary to readers of proposals, orders or
     * invoices.
     */
    public function requiredRights(): array
    {
        return ['facture.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * Read the payment modes, each reduced to its id, code and label.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $modes = array_map(fn(array $mode): array => [
            'id' => (int) ($mode['id'] ?? 0),
            'code' => $mode['code'] ?? null,
            'label' => $mode['label'] ?? null,
        ], $this->customerPaymentModes($context));

        return $this->json(['count' => count($modes), 'items' => $modes]);
    }
}
