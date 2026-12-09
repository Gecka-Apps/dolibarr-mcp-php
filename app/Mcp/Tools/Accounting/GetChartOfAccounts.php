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
 * Lists the accounts of the chart of accounts selected in the accounting
 * setup, with the right the Dolibarr chart of accounts page checks.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_chart_of_accounts')]
#[Description('List the accounts of the chart of accounts selected in the Dolibarr accounting setup (number, label, parent account, type), read from the Dolibarr database, filtered by account number prefix or label, ordered by account number. Returns the chart in use and one page of accounts with the account count; has_more tells whether further pages exist. Use it to find the account number to pass to get_ledger_entries or get_trial_balance.')]
class GetChartOfAccounts extends DolibarrTool
{
    /**
     * Default page size.
     */
    private const CHART_LIMIT = 50;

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
            'account' => $schema->string()
                ->max(32)
                ->description("Account number or prefix: '41' covers every account starting with 41"),
            'query' => $schema->string()
                ->max(255)
                ->description('Text contained in the account label, taken literally'),
            'active_only' => $schema->boolean()
                ->description('Leave out the accounts disabled in Dolibarr (default: true)')
                ->default(true),
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->description(sprintf('Maximum number of accounts to return, from 1 to %d (default: %d)', self::MAX_LIMIT, self::CHART_LIMIT))
                ->default(self::CHART_LIMIT),
            'page' => $schema->integer()
                ->min(1)
                ->max(self::MAX_PAGE)
                ->description('Page number, from 1 (default: 1)')
                ->default(1),
        ];
    }

    /**
     * Find the chart CHARTOFACCOUNTS names, the value of the entity
     * overriding the one shared by all, then count and page its accounts.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $sql = app(SqlGateway::class);
        $prefix = $sql->prefix();

        $chart = $sql->select(<<<SQL
            SELECT s.pcg_version, s.label
            FROM {$prefix}accounting_system s
            WHERE s.rowid = (
                SELECT c.value FROM {$prefix}const c
                WHERE c.name = 'CHARTOFACCOUNTS' AND c.entity IN (0, ?)
                ORDER BY c.entity DESC
                LIMIT 1
            )
            SQL, [$sql->entity()])[0] ?? null;

        if ($chart === null) {
            return Response::error('No chart of accounts is selected in the Dolibarr accounting setup: the CHARTOFACCOUNTS setting is missing or names a chart that does not exist.');
        }

        $conditions = ['aa.entity = ?', 'aa.fk_pcg_version = ?'];
        $bindings = [$sql->entity(), (string) $chart['pcg_version']];

        if ($request->filled('account')) {
            $conditions[] = 'aa.account_number LIKE ?';
            $bindings[] = addcslashes($request->string('account')->trim()->toString(), '\\%_') . '%';
        }

        if ($request->filled('query')) {
            $conditions[] = 'aa.label LIKE ?';
            $bindings[] = '%' . addcslashes($request->string('query')->toString(), '\\%_') . '%';
        }

        if ($request->boolean('active_only', true)) {
            $conditions[] = 'aa.active = 1';
        }

        $where = implode(' AND ', $conditions);
        $limit = $request->integer('limit', self::CHART_LIMIT);
        $page = $request->integer('page', 1);

        $count = (int) ($sql->select("SELECT COUNT(*) AS total_count FROM {$prefix}accounting_account aa WHERE {$where}", $bindings)[0]['total_count'] ?? 0);

        $rows = $sql->select(<<<SQL
            SELECT
                aa.account_number,
                aa.label,
                aa.labelshort,
                parent.account_number AS parent_account,
                aa.pcg_type,
                aa.active,
                aa.reconcilable
            FROM {$prefix}accounting_account aa
            LEFT JOIN {$prefix}accounting_account parent
                ON parent.rowid = aa.account_parent AND parent.entity = aa.entity
            WHERE {$where}
            ORDER BY aa.account_number, aa.rowid
            LIMIT ? OFFSET ?
            SQL, [...$bindings, $limit, ($page - 1) * $limit]);

        return $this->json([
            'chart' => ['pcg_version' => $chart['pcg_version'], 'label' => $chart['label']],
            'total_count' => $count,
            'page' => $page,
            'count' => count($rows),
            'has_more' => ($page - 1) * $limit + count($rows) < $count,
            'items' => array_map(fn(array $row): array => [
                'account' => $row['account_number'],
                'label' => $row['label'],
                'short_label' => $row['labelshort'] === '' ? null : $row['labelshort'],
                'parent_account' => $row['parent_account'],
                'type' => $row['pcg_type'],
                'active' => (bool) $row['active'],
                'reconcilable' => (bool) $row['reconcilable'],
            ], $rows),
        ]);
    }
}
