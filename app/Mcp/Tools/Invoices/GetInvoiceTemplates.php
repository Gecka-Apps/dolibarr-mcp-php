<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the recurring invoice templates.
 *
 * The list endpoint exists from Dolibarr 23.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_invoice_templates')]
#[RequiresDolibarr(min: '23')]
#[Description('Get a paginated list of template invoices (recurring invoices), optionally those of one customer or of one status. A template is the model Dolibarr generates invoices from on a schedule, not an invoice itself.')]
class GetInvoiceTemplates extends InvoiceTool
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
                ->description('Only the templates of this customer (Dolibarr third party ID).'),
            'status' => $schema->string()
                ->enum($this->entity('invoice_template')->statuses())
                ->description('Only templates of this status: draft (no recurrence set), active (generating invoices) or suspended. Default: every status.'),
            ...$this->listParameters($schema, 'invoice_template', 'templates'),
        ];
    }

    /**
     * Query the template list with the optional filters.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'invoice_template');

        if ($request->filled('socid')) {
            $query = $this->withCriteria($query, [$this->thirdPartyCriterion($request->integer('socid'))]);
        }

        if ($request->filled('status')) {
            $query['status'] = $request->string('status')->toString();
        }

        return $this->listResponse($request, 'invoice_template', $context->client->list('invoices/templates', $query));
    }
}
