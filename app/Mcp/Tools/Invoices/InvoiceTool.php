<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Mcp\Tools\WorksOnDocuments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;

/**
 * Behaviour shared by the customer invoice tools: reading an invoice and
 * checking its status, the line arguments and the payment modes.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
abstract class InvoiceTool extends DolibarrTool
{
    use WorksOnDocuments;

    /**
     * Invoice statuses (llx_facture.fk_statut) as the API returns them.
     */
    protected const string DRAFT = '0';

    protected const string UNPAID = '1';

    /**
     * Name of each invoice status, as the status filter of the invoice
     * list spells it.
     */
    protected const array STATUS_NAMES = ['0' => 'draft', '1' => 'unpaid', '2' => 'paid', '3' => 'cancelled'];

    /**
     * The invoice with its lines, as Dolibarr returns it.
     *
     * @return array<string, mixed>
     *
     * @throws DolibarrApiException
     */
    protected function fetchInvoice(McpContext $context, int $id): array
    {
        return $this->fetchDocument($context, "invoices/{$id}");
    }

    /**
     * Refuse an invoice that is not in the given status, for an action other
     * than changing a draft.
     *
     * @param  array<string, mixed>  $invoice
     *
     * @throws ValidationException
     */
    protected function requireStatus(array $invoice, string $status, string $action): void
    {
        $current = (string) ($invoice['status'] ?? '');

        if ($current === $status) {
            return;
        }

        throw ValidationException::withMessages([
            'invoice_id' => sprintf(
                'Invoice %s is %s: only %s invoices can be %s.',
                $invoice['ref'] ?? $invoice['id'] ?? '?',
                self::STATUS_NAMES[$current] ?? "in status {$current}",
                self::STATUS_NAMES[$status],
                $action,
            ),
        ]);
    }

    /**
     * Refuse a due date before the invoice date, as the Dolibarr invoice
     * card does. A missing date passes.
     *
     * @throws ValidationException
     */
    protected function refuseDueDateBefore(?int $date, ?int $dueDate): void
    {
        if ($date !== null && $dueDate !== null && $dueDate < $date) {
            throw ValidationException::withMessages(['due_date' => 'The due date cannot be before the invoice date.']);
        }
    }

    /**
     * Arguments of an invoice line.
     *
     * @return array<string, Type>
     */
    protected function lineArguments(JsonSchema $schema): array
    {
        return [
            'desc' => $schema->string()->description('Line description. Required for a free line, optional with product_id.'),
            'qty' => $schema->number()->description('Quantity')->required(),
            'subprice' => $schema->number()->description('Unit price excluding tax')->required(),
            'tva_tx' => $schema->number()->min(0)->max(100)->description('VAT rate in percent, one of the rates of the company country (e.g. 11 for 11 %)')->required(),
            'remise_percent' => $schema->number()->min(0)->max(100)->description('Discount in percent (default: none)'),
            'product_id' => $schema->integer()->min(1)->description('Dolibarr ID of the product or service sold, whose type then applies'),
            'product_type' => $schema->integer()->enum([0, 1])->description('Type of a free line: 0 for a product, 1 for a service. Required without product_id, refused with it.'),
        ];
    }

    /**
     * Line payload of the invoice API from line arguments that follow the
     * rule of document lines.
     *
     * Dolibarr takes the type of a product line from the product, so
     * product_type is sent for a free line only.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    protected function linePayload(array $line): array
    {
        $payload = [
            'desc' => $line['desc'] ?? '',
            'qty' => $line['qty'],
            'subprice' => $line['subprice'],
            'tva_tx' => $line['tva_tx'],
        ];

        if (isset($line['remise_percent'])) {
            $payload['remise_percent'] = $line['remise_percent'];
        }

        if (isset($line['product_id'])) {
            $payload['fk_product'] = $line['product_id'];
        } else {
            $payload['product_type'] = $line['product_type'];
        }

        return $payload;
    }

    /**
     * Active payment modes of the dictionary usable for customer
     * payments: type 0 is for customers, 2 for both, 1 for suppliers only.
     * The dictionary holds a few entries, all read at once.
     *
     * @return list<array<string, mixed>>
     *
     * @throws DolibarrApiException
     */
    protected function customerPaymentModes(McpContext $context): array
    {
        $modes = $context->client->list('setup/dictionary/payment_types', ['limit' => self::MAX_LIMIT]);

        return array_values(array_filter($modes, fn(mixed $mode): bool => is_array($mode) && (string) ($mode['type'] ?? '') !== '1'));
    }

    /**
     * Identity, status and totals of an invoice.
     *
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    protected function totals(array $invoice): array
    {
        $shaped = $this->shaper()->shape('invoice:full', $invoice, ['id', 'ref', 'status', 'total_ht', 'total_tva', 'total_ttc']);

        return is_array($shaped) ? $shaped : [];
    }
}
