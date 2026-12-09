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
 * Pages through the invoices of one customer, in the standard tier.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_invoices')]
#[Description('Get the invoices of one customer, optionally of one status, a page at a time, each with its main fields and its lines. Use this rather than get_invoices to look for the invoices of a given customer.')]
class SearchInvoices extends InvoiceTool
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
        return [
            'socid' => $schema->integer()
                ->min(1)
                ->description('Dolibarr ID of the customer (third party) whose invoices to return.')
                ->required(),
            'status' => $schema->string()
                ->enum($this->entity('invoice')->statuses())
                ->description('Only invoices of this status: draft, unpaid (validated, not paid), paid, or cancelled (abandoned). Default: every status.'),
            ...$this->listParameters($schema, 'invoice', 'invoices'),
        ];
    }

    /**
     * Query the invoice list with the customer filter and the standard
     * fields.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'invoice');
        $query['properties'] = $this->shaper()->properties('invoice:standard', $this->fields($request));
        $query = $this->withCriteria($query, [$this->thirdPartyCriterion($request->integer('socid'))]);

        if ($request->filled('status')) {
            $query['status'] = $request->string('status')->toString();
        }

        return $this->listResponse($request, 'invoice:standard', $context->client->list('invoices', $query));
    }
}
