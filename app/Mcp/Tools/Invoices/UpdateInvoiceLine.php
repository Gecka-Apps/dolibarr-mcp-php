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
 * Changes a line of a draft customer invoice, keeping what is not given.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_invoice_line')]
#[Description('Change the description, quantity, unit price, VAT rate, discount, or the type of a free line, of a line of a draft invoice; everything not given stays as it is. The product of a line cannot be changed (delete the line and add another). Returns the updated line and the new totals of the invoice. A validated invoice is refused.')]
class UpdateInvoiceLine extends InvoiceTool
{
    /**
     * Arguments that change the line, under the name the line API uses.
     */
    private const array CHANGES = ['desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_type'];

    /**
     * Fields of the current line sent back with the changes: the line
     * update of Dolibarr replaces every one of them, an absent one with
     * its empty value.
     */
    private const array CARRIED = [
        'desc', 'subprice', 'qty', 'remise_percent', 'date_start', 'date_end',
        'tva_tx', 'localtax1_tx', 'localtax2_tx', 'info_bits', 'product_type',
        'fk_parent_line', 'fk_fournprice', 'pa_ht', 'label', 'special_code',
        'array_options', 'situation_percent', 'fk_unit', 'multicurrency_subprice',
        'ref_ext', 'rang',
    ];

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
        $line = $this->lineArguments($schema);

        return [
            'invoice_id' => $schema->integer()->min(1)->description('Dolibarr ID of the draft invoice.')->required(),
            'line_id' => $schema->integer()->min(1)->description('Dolibarr ID of the line, as get_invoice_by_id lists it.')->required(),
            'desc' => $line['desc']->required(false)->description('New line description'),
            'qty' => $line['qty']->required(false)->description('New quantity'),
            'subprice' => $line['subprice']->required(false)->description('New unit price excluding tax'),
            'tva_tx' => $line['tva_tx']->required(false)->description('New VAT rate in percent, one of the rates of the company country'),
            'remise_percent' => $line['remise_percent']->description('New discount in percent, 0 for none'),
            'product_type' => $line['product_type']->description('New type of a free line: 0 for a product, 1 for a service. Refused on a line of a catalogue product.'),
        ];
    }

    /**
     * Read the line from the invoice, check the invoice is a draft and the
     * line is one of its own, and send the whole line with the changes.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $changes = array_intersect_key($request->all(), array_flip(self::CHANGES));

        if ($changes === []) {
            throw $this->nothingToChange('invoice_id', 'line_id');
        }

        $invoiceId = $request->integer('invoice_id');
        $lineId = $request->integer('line_id');
        $invoice = $this->fetchInvoice($context, $invoiceId);
        $this->requireDraft($invoice, 'Invoice');
        $line = $this->documentLine($invoice, $lineId, 'Invoice');

        if (($refused = $this->productTypeChangeError($line, $lineId, $changes)) !== null) {
            return $refused;
        }

        $updated = $context->client->put("invoices/{$invoiceId}/lines/{$lineId}", $this->lineUpdatePayload($line, self::CARRIED, $changes));
        $updated = is_array($updated) ? $updated : [];

        $lines = array_values(array_filter(
            $updated['lines'] ?? [],
            fn(mixed $item): bool => is_array($item) && (int) ($item['id'] ?? $item['rowid'] ?? 0) === $lineId,
        ));

        return $this->json([
            'line' => $lines === [] ? null : $this->shapeLine('invoice', $lines[0]),
            'invoice' => $this->totals($updated),
        ]);
    }
}
