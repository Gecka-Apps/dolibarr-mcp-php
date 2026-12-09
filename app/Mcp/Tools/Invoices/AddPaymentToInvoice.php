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
 * Records the payment of the remaining amount of a customer invoice.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('add_payment_to_invoice')]
#[Description('Record the payment of the whole remaining amount of a validated, unpaid invoice into a bank account, and return the payment id and the amount. The bank account comes from get_bank_accounts and the payment mode from get_payment_modes: both are required, never guessed. A cheque also needs the name of its issuer.')]
class AddPaymentToInvoice extends InvoiceTool
{
    /**
     * Code of the cheque payment mode, which Dolibarr records only with
     * the name of the issuer.
     */
    private const string CHEQUE = 'CHQ';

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
     * Dolibarr checks the right to create invoices up to 23, and the
     * payment right from 24. Reading the invoice and the payment modes
     * takes the right to read invoices.
     */
    public function requiredRights(): array
    {
        return ['facture.lire', $this->version()->pick(['22' => 'facture.creer', '24' => 'facture.paiement'])];
    }

    /**
     * {@inheritDoc}
     *
     * Lengths are those of the llx_paiement and llx_bank columns.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'invoice_id' => $schema->integer()->min(1)->description('Dolibarr ID of the validated, unpaid invoice.')->required(),
            'date' => $schema->string()->format('date')->description('Payment date, YYYY-MM-DD.')->required(),
            'payment_mode_id' => $schema->integer()->min(1)->description('ID of the payment mode, as get_payment_modes lists it.')->required(),
            'account_id' => $schema->integer()->min(1)->description('ID of the bank account receiving the payment, as get_bank_accounts lists it.')->required(),
            'num_payment' => $schema->string()->max(50)->description('Payment reference, such as the cheque or transfer number.'),
            'cheque_issuer' => $schema->string()->max(255)->description('Name of the issuer of a cheque. Required for a cheque.'),
            'cheque_bank' => $schema->string()->max(255)->description('Bank of a cheque.'),
            'close_paid' => $schema->boolean()->description('Classify the invoice as paid once the payment covers it (default: true).')->default(true),
        ];
    }

    /**
     * Check the invoice is validated with something left to pay and the
     * payment mode is one for customers, then record the payment.
     *
     * Dolibarr always pays the remaining amount, which is returned as the
     * amount paid. It does not check the payment mode against its
     * dictionary, and refuses a cheque without issuer only after
     * creating the payment.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('invoice_id');
        $invoice = $this->fetchInvoice($context, $id);
        $this->requireStatus($invoice, self::UNPAID, 'paid');

        $amount = $invoice['remaintopay'] ?? null;

        if (! is_numeric($amount) || (float) $amount == 0.0) {
            throw ValidationException::withMessages([
                'invoice_id' => sprintf('Invoice %s has nothing left to pay.', $invoice['ref'] ?? $id),
            ]);
        }

        $mode = $this->paymentMode($context, $request->integer('payment_mode_id'));

        if (($mode['code'] ?? null) === self::CHEQUE && ! $request->filled('cheque_issuer')) {
            throw ValidationException::withMessages(['cheque_issuer' => 'A cheque payment needs the name of its issuer.']);
        }

        $payload = [
            'datepaye' => app(DolibarrDates::class)->timestamp($request->string('date')->toString()),
            'paymentid' => $request->integer('payment_mode_id'),
            'closepaidinvoices' => $request->boolean('close_paid', true) ? 'yes' : 'no',
            'accountid' => $request->integer('account_id'),
        ];

        foreach (['num_payment' => 'num_payment', 'cheque_issuer' => 'chqemetteur', 'cheque_bank' => 'chqbank'] as $argument => $field) {
            if ($request->filled($argument)) {
                $payload[$field] = $request->string($argument)->toString();
            }
        }

        $paymentId = $context->client->post("invoices/{$id}/payments", $payload);

        return $this->json([
            'payment_id' => $this->createdId($paymentId),
            'invoice_id' => $id,
            'amount' => $amount,
        ]);
    }

    /**
     * Active payment mode of the dictionary usable for customer payments.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException when the id names no such mode
     */
    private function paymentMode(McpContext $context, int $modeId): array
    {
        foreach ($this->customerPaymentModes($context) as $mode) {
            if ((int) ($mode['id'] ?? 0) === $modeId) {
                return $mode;
            }
        }

        throw ValidationException::withMessages([
            'payment_mode_id' => "No active payment mode for customer payments has the id {$modeId}.",
        ]);
    }
}
