<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Dolibarr\DolibarrDates;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Changes the dates of a draft customer invoice.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_invoice')]
#[Description('Change the invoice date or the payment due date of a draft invoice, and return the invoice. A validated invoice is refused.')]
class UpdateInvoice extends InvoiceTool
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
            'date' => $schema->string()->format('date')->description('New invoice date, YYYY-MM-DD.'),
            'due_date' => $schema->string()->format('date')->description('New payment due date, YYYY-MM-DD, not before the invoice date.'),
        ];
    }

    /**
     * Check the invoice is a draft and the due date still follows the
     * invoice date, then send the new dates.
     *
     * Dolibarr updates the header of a validated invoice as well, so the
     * status is checked here.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if (! $request->filled('date') && ! $request->filled('due_date')) {
            throw $this->nothingToChange('invoice_id');
        }

        $invoice = $this->fetchInvoice($context, $request->integer('invoice_id'));
        $this->requireDraft($invoice, 'Invoice');

        $payload = [];
        $dates = app(DolibarrDates::class);

        if ($request->filled('date')) {
            $payload['date'] = $dates->timestamp($request->string('date')->toString());
        }

        if ($request->filled('due_date')) {
            $payload['date_lim_reglement'] = $dates->timestamp($request->string('due_date')->toString());
        }

        $current = fn(mixed $value): ?int => is_numeric($value) ? (int) $value : null;
        $this->refuseDueDateBefore(
            $payload['date'] ?? $current($invoice['date'] ?? null),
            $payload['date_lim_reglement'] ?? $current($invoice['date_lim_reglement'] ?? null),
        );

        $updated = $context->client->put("invoices/{$request->integer('invoice_id')}", $payload);

        return $this->json($this->shaper()->shape('invoice:standard', $updated));
    }
}
