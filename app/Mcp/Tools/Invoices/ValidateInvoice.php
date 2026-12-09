<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Validates a draft customer invoice, which gives it its final number.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('validate_invoice')]
#[Description('Validate a draft invoice: Dolibarr gives it its final number and it becomes unpaid, ready to send and to receive payments. Returns the validated invoice. Check the invoice first: a numbered invoice cannot simply be deleted afterwards.')]
class ValidateInvoice extends InvoiceTool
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
        return ['facture.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'invoice_id' => $schema->integer()->min(1)->description('Dolibarr ID of the draft invoice.')->required(),
            'warehouse_id' => $schema->integer()->min(1)->description('Dolibarr ID of the warehouse the products leave, when Dolibarr is set to decrease stock on invoice validation. Without it, no stock moves.'),
        ];
    }

    /**
     * Check the invoice is a draft and validate it.
     *
     * Dolibarr answers a validated invoice with HTTP 304, so the status is
     * checked here.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('invoice_id');
        $this->requireStatus($this->fetchInvoice($context, $id), self::DRAFT, 'validated');

        $payload = $request->filled('warehouse_id') ? ['idwarehouse' => $request->integer('warehouse_id')] : [];
        $validated = $context->client->post("invoices/{$id}/validate", $payload);

        return $this->json($this->shaper()->shape('invoice:standard', $validated));
    }
}
