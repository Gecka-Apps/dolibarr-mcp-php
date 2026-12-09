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
 * Links a customer invoice to a project of its customer.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('set_invoice_project')]
#[Description('Link an invoice, draft or validated, to a project, replacing any previous link. The project must belong to the customer of the invoice or to no third party.')]
class SetInvoiceProject extends InvoiceTool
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
     *
     * The project is read first, which takes the right to read projects.
     */
    public function requiredRights(): array
    {
        return ['facture.creer', 'projet.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'invoice_id' => $schema->integer()->min(1)->description('Dolibarr ID of the invoice.')->required(),
            'project_id' => $schema->integer()->min(1)->description('Dolibarr ID of the project.')->required(),
        ];
    }

    /**
     * Read the invoice and the project, refuse a project of another third
     * party, and set the link.
     *
     * The invoice API links a project of any third party, and reading the
     * project applies the project visibility of the user.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $invoiceId = $request->integer('invoice_id');
        $projectId = $request->integer('project_id');
        $invoice = $this->fetchInvoice($context, $invoiceId);
        $project = $context->client->get("projects/{$projectId}");
        $owner = is_array($project) ? (string) ($project['socid'] ?? '') : '';

        if (! in_array($owner, ['', '0'], true) && $owner !== (string) ($invoice['socid'] ?? '')) {
            throw ValidationException::withMessages([
                'project_id' => sprintf('Project %s belongs to another third party than the customer of invoice %s.', $project['ref'] ?? $projectId, $invoice['ref'] ?? $invoiceId),
            ]);
        }

        $updated = $context->client->put("invoices/{$invoiceId}", ['fk_project' => $projectId]);

        return $this->json($this->shaper()->shape('invoice:full', $updated, ['id', 'ref', 'socid', 'fk_project']));
    }
}
