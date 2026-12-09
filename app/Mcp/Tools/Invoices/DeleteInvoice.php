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
 * Deletes a customer invoice that Dolibarr considers erasable.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_invoice')]
#[Description('Permanently delete an invoice with its lines. Dolibarr refuses an invoice it cannot erase, such as a validated invoice that is not the last one, has payments or is in accounting. This cannot be undone.')]
class DeleteInvoice extends InvoiceTool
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
     */
    public function requiredRights(): array
    {
        return ['facture.supprimer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'invoice_id' => $schema->integer()->min(1)->description('Dolibarr ID of the invoice to delete.')->required(),
        ];
    }

    /**
     * Read the invoice, so the answer names what was deleted, and delete
     * it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('invoice_id');
        $invoice = $this->fetchInvoice($context, $id);

        $context->client->delete("invoices/{$id}");

        return $this->json(['deleted' => $this->deletedDocument($invoice)]);
    }
}
