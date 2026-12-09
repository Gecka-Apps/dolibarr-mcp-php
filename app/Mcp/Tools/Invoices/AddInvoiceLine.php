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
 * Adds a line at the end of a draft customer invoice.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('add_invoice_line')]
#[Description('Add a line at the end of a draft invoice and return the id of the new line. The line is either a product or service of the catalogue (product_id), to use whenever the product exists in Dolibarr, or a free line (desc and product_type). A validated invoice is refused.')]
class AddInvoiceLine extends InvoiceTool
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
            ...$this->lineArguments($schema),
        ];
    }

    /**
     * Check the invoice is a draft and post the line after the others.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if (($error = $this->lineRuleError($request->all())) !== null) {
            return Response::error($error);
        }

        $payload = $this->linePayload($request->all());

        $id = $request->integer('invoice_id');
        $invoice = $this->fetchInvoice($context, $id);
        $this->requireDraft($invoice, 'Invoice');
        $payload['rang'] = $this->nextLineRank($invoice);

        return $this->json(['line_id' => $this->createdId($context->client->post("invoices/{$id}/lines", $payload))]);
    }
}
