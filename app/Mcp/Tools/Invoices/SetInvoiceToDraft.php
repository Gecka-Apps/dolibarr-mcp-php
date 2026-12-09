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
 * Sets a validated customer invoice without payment back to draft.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('set_invoice_to_draft')]
#[Description('Set a validated invoice that has received no payment back to draft, so its lines can be changed before validating it again; it keeps its number. Returns the invoice. Do not use it on an invoice already sent to the customer or recorded in accounting.')]
class SetInvoiceToDraft extends InvoiceTool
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
            'invoice_id' => $schema->integer()->min(1)->description('Dolibarr ID of the validated invoice.')->required(),
            'warehouse_id' => $schema->integer()->min(1)->description('Dolibarr ID of the warehouse the products return to, when Dolibarr is set to decrease stock on invoice validation.'),
        ];
    }

    /**
     * Check the invoice is validated and unpaid, then set it back to
     * draft.
     *
     * The API sets any invoice back to draft, paid and abandoned ones
     * included, where the Dolibarr invoice card offers it only for a
     * validated invoice without payment, credit note or deposit used.
     * Whether its lines went to accounting is not visible through the API.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('invoice_id');
        $invoice = $this->fetchInvoice($context, $id);
        $this->requireStatus($invoice, self::UNPAID, 'set back to draft');

        $settled = array_sum(array_map(floatval(...), [
            $invoice['totalpaid'] ?? 0,
            $invoice['totalcreditnotes'] ?? 0,
            $invoice['totaldeposits'] ?? 0,
        ]));

        if ($settled != 0.0) {
            throw ValidationException::withMessages([
                'invoice_id' => sprintf('Invoice %s has payments, credit notes or deposits applied: it cannot be set back to draft.', $invoice['ref'] ?? $id),
            ]);
        }

        $payload = $request->filled('warehouse_id') ? ['idwarehouse' => $request->integer('warehouse_id')] : [];
        $draft = $context->client->post("invoices/{$id}/settodraft", $payload);

        return $this->json($this->shaper()->shape('invoice:standard', $draft));
    }
}
