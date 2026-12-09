<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Invoices;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the open bank and cash accounts.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_bank_accounts')]
#[Description('List the open bank and cash accounts with their id, reference, label, type (0 savings, 1 current, 2 cash) and currency. Use it to choose the account_id of add_payment_to_invoice.')]
class GetBankAccounts extends InvoiceTool
{
    /**
     * Number of accounts read, far above what a company holds.
     */
    private const int LIMIT = 100;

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
        return ['banque.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * Read the accounts that are not closed, in the summary fields.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $accounts = $context->client->list('bankaccounts', [
            'limit' => self::LIMIT,
            'sortfield' => 't.rowid',
            'sortorder' => 'ASC',
            'sqlfilters' => '(t.clos:=:0)',
            'properties' => $this->shaper()->properties('bank_account'),
        ]);

        return $this->json(['count' => count($accounts), 'items' => $this->shaper()->shape('bank_account', array_values($accounts))]);
    }
}
