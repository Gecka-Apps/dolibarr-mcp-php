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
 * Reads one recurring invoice template with its lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_invoice_template_by_id')]
#[Description('Get the details of exactly one template invoice (recurring invoice) by numeric ID, including its lines and recurrence settings (frequency, next generation date, number of invoices generated).')]
class GetInvoiceTemplateById extends InvoiceTool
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
            'template_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr template invoice ID.')
                ->required(),
            ...$this->detailParameters($schema, 'invoice_template'),
        ];
    }

    /**
     * Fetch the template, which Dolibarr returns with its lines.
     *
     * Dolibarr answers an unknown id with HTTP 200 and every field empty.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('template_id');
        $template = $context->client->get("invoices/templates/{$id}");

        if (! is_array($template) || empty($template['id'])) {
            return Response::error("No invoice template has the id {$id}.");
        }

        $this->refuseUnknownFields($this->fields($request), [$template]);

        return $this->json($this->shaper()->shape('invoice_template:full', $template, $this->fields($request)));
    }
}
