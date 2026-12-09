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
 * Deletes a line of a draft customer invoice.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_invoice_line')]
#[Description('Delete a line of a draft invoice. Returns the deleted line and the new totals of the invoice. A validated invoice is refused.')]
class DeleteInvoiceLine extends InvoiceTool
{
    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Delete;
    }

    /**
     * {@inheritDoc}
     *
     * Dolibarr deletes the line of a draft invoice with the right to
     * create invoices.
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
            'line_id' => $schema->integer()->min(1)->description('Dolibarr ID of the line to delete, as get_invoice_by_id lists it.')->required(),
        ];
    }

    /**
     * Check the invoice is a draft and the line is one of its own, then
     * delete it.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $invoiceId = $request->integer('invoice_id');
        $lineId = $request->integer('line_id');
        $invoice = $this->fetchInvoice($context, $invoiceId);
        $this->requireDraft($invoice, 'Invoice');
        $line = $this->documentLine($invoice, $lineId, 'Invoice');

        $remaining = $context->client->delete("invoices/{$invoiceId}/lines/{$lineId}");

        return $this->json([
            'deleted_line' => $this->shapeLine('invoice', $line),
            'invoice' => $this->totals(is_array($remaining) ? $remaining : []),
        ]);
    }
}
