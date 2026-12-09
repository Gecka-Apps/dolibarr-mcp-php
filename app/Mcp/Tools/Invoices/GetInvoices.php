<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the customer invoices of Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_invoices')]
#[Description('Get a paginated list of invoices from Dolibarr, optionally filtered by status. Use this only if you really need a list of many invoices (e.g. overviews, reports). Do not use this as a search-by-customer or search-by-reference tool.')]
class GetInvoices extends DolibarrTool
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
            ...$this->listParameters($schema, 'invoice', 'invoices'),
            'status' => $schema->string()
                ->enum($this->entity('invoice')->statuses())
                ->description('Only invoices of this status: draft, unpaid (validated, not paid), paid, or cancelled (abandoned). Default: every status.'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'invoice');

        if ($request->filled('status')) {
            $query['status'] = $request->string('status')->toString();
        }

        return $this->listResponse($request, 'invoice', $context->client->list('invoices', $query));
    }
}
