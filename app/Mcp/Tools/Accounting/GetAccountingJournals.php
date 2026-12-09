<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Accounting;

use App\Dolibarr\Contracts\SqlGateway;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the accounting journals, with the right the Dolibarr journal setup
 * page checks.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_accounting_journals')]
#[Description('List the accounting journals of Dolibarr, read from its database: code, label and nature (miscellaneous, sales, purchases, bank, expense_reports, cash_sales, inventory, opening_balance), ordered by code. The code is what get_ledger_entries takes as journal.')]
class GetAccountingJournals extends DolibarrTool
{
    /**
     * Journal natures by the value of llx_accounting_journal.nature, as
     * AccountingJournal::$nature_maps lists them. Cash sales (6) exist from
     * Dolibarr 24.
     */
    private const NATURES = [
        1 => 'miscellaneous',
        2 => 'sales',
        3 => 'purchases',
        4 => 'bank',
        5 => 'expense_reports',
        6 => 'cash_sales',
        8 => 'inventory',
        9 => 'opening_balance',
    ];

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Accounting;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['accounting.chartofaccount'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'active_only' => $schema->boolean()
                ->description('Leave out the journals disabled in Dolibarr (default: true)')
                ->default(true),
        ];
    }

    /**
     * Read the journals of the entity.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $sql = app(SqlGateway::class);
        $active = $request->boolean('active_only', true) ? ' AND j.active = 1' : '';

        $rows = $sql->select(<<<SQL
            SELECT j.code, j.label, j.nature, j.active
            FROM {$sql->prefix()}accounting_journal j
            WHERE j.entity = ?{$active}
            ORDER BY j.code
            SQL, [$sql->entity()]);

        return $this->json([
            'count' => count($rows),
            'items' => array_map(fn(array $row): array => [
                'code' => $row['code'],
                'label' => $row['label'],
                'nature' => self::NATURES[(int) $row['nature']] ?? (string) $row['nature'],
                'active' => (bool) $row['active'],
            ], $rows),
        ]);
    }
}
