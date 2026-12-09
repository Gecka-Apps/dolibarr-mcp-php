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
 * Creates a draft customer invoice, with or without lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_invoice')]
#[Description('Create a new draft invoice for a customer and return its id. The lines can be given here or added afterwards with add_invoice_line; the draft gets its final number with validate_invoice. Use a product_id on a line whenever the product exists in Dolibarr. Never use this to change an existing invoice.')]
class CreateInvoice extends InvoiceTool
{
    /**
     * Largest number of lines created with the invoice.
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
            'socid' => $schema->integer()->min(1)->description('Dolibarr ID of the customer (third party) to invoice.')->required(),
            'date' => $schema->string()->format('date')->description('Invoice date, YYYY-MM-DD. Default: today.'),
            'due_date' => $schema->string()->format('date')->description('Payment due date, YYYY-MM-DD, not before the invoice date. Default: the invoice date.'),
            'lines' => $schema->array()
                ->max(self::MAX_LINES)
                ->items($schema->object($this->lineArguments($schema))->withoutAdditionalProperties())
                ->description(sprintf('Lines of the invoice, in order, up to %d. Default: none.', self::MAX_LINES)),
        ];
    }

    /**
     * Post the invoice with its lines, which Dolibarr inserts in the same
     * transaction, and return its identifier.
     *
     * Dolibarr checks access to the customer from 23.0.3 only.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $lines = array_values($request->array('lines'));

        if (($refused = $this->inlineLinesError($lines)) !== null) {
            return $refused;
        }

        $payload = ['socid' => $request->integer('socid')];

        if ($lines !== []) {
            $payload['lines'] = $this->withInlineRanks(array_map($this->linePayload(...), $lines));
        }

        $dates = app(DolibarrDates::class);
        $date = $request->filled('date') ? $dates->timestamp($request->string('date')->toString()) : null;

        if ($date !== null) {
            $payload['date'] = $date;
        }

        if ($request->filled('due_date')) {
            $payload['date_lim_reglement'] = $dates->timestamp($request->string('due_date')->toString());
            $this->refuseDueDateBefore($date ?? $dates->today()->getTimestamp(), $payload['date_lim_reglement']);
        }

        $this->requireVisibleThirdParty($context, $payload['socid'], '23.0.3');

        return $this->json(['id' => $this->createdId($context->client->post('invoices', $payload))]);
    }
}
