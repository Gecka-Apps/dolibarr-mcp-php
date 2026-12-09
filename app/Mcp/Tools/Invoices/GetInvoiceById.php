<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Reads one customer invoice with its lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_invoice_by_id')]
#[Description('Get the details of exactly one invoice by numeric ID, including line items. Use this only when you already know the internal Dolibarr invoice_id. Do not pass invoice reference here.')]
class GetInvoiceById extends DolibarrTool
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
            'invoice_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr invoice ID.')
                ->required(),
            ...$this->detailParameters($schema, 'invoice'),
        ];
    }

    /**
     * Fetch the invoice, which Dolibarr returns with its lines.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $invoice = $context->client->get("invoices/{$request->integer('invoice_id')}");
        $this->refuseUnknownFields($this->fields($request), [$invoice]);

        return $this->json($this->shaper()->shape('invoice:full', $invoice, $this->fields($request)));
    }
}
