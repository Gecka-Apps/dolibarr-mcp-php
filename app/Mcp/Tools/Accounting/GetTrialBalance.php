<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Accounting;

use App\Dolibarr\Contracts\SqlGateway;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Debit, credit and balance per account over a period, as the Dolibarr
 * balance page computes them.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_trial_balance')]
#[Description('Get the trial balance from the Dolibarr general ledger: total debit, total credit and balance (debit minus credit) per account over a period, optionally one row per subledger (customer or supplier) account, ordered by account number. The journal filter restricts it to the entries of one journal, whose codes come from get_accounting_journals. Returns one page of rows plus the row count and the totals of the whole selection; has_more tells whether further pages exist. Every ledger entry counts, validated (locked) in Dolibarr or not. Balances cover the period only: entries dated before date_from are not carried forward.')]
class GetTrialBalance extends LedgerTool
{
    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->periodParameters($schema, '6'),
            ...$this->journalParameter($schema),
            'by_subledger' => $schema->boolean()
                ->description('One row per account and subledger account, leaving out entries without a subledger account (default: false)')
                ->default(false),
            ...$this->pageParameters($schema, 'rows'),
        ];
    }

    /**
     * Total the selection, count its rows and read the requested page.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $sql = app(SqlGateway::class);

        [$where, $bindings] = $this->ledgerConditions($request, $sql);

        if (($missing = $this->missingLedger($sql)) !== null) {
            return $missing;
        }

        $limit = $request->integer('limit', self::LEDGER_LIMIT);
        $page = $request->integer('page', 1);
        $bySubledger = $request->boolean('by_subledger');

        if ($bySubledger) {
            $where .= " AND t.subledger_account IS NOT NULL AND t.subledger_account <> ''";
            $columns = 't.numero_compte AS account, t.subledger_account, MAX(t.subledger_label) AS label';
            $group = 't.numero_compte, t.subledger_account';
        } else {
            $columns = 't.numero_compte AS account, MAX(t.label_compte) AS label';
            $group = 't.numero_compte';
        }

        $totals = $sql->select(<<<SQL
            SELECT
                COUNT(DISTINCT {$group}) AS total_count,
                ROUND(COALESCE(SUM(t.debit), 0), 2) AS total_debit,
                ROUND(COALESCE(SUM(t.credit), 0), 2) AS total_credit
            FROM {$sql->prefix()}accounting_bookkeeping t
            WHERE {$where}
            SQL, $bindings)[0] ?? [];

        $rows = $sql->select(<<<SQL
            SELECT
                {$columns},
                SUM(t.debit) AS debit,
                SUM(t.credit) AS credit
            FROM {$sql->prefix()}accounting_bookkeeping t
            WHERE {$where}
            GROUP BY {$group}
            ORDER BY {$group}
            LIMIT ? OFFSET ?
            SQL, [...$bindings, $limit, ($page - 1) * $limit]);

        $count = (int) ($totals['total_count'] ?? 0);
        $debit = $this->amount($totals['total_debit'] ?? 0);
        $credit = $this->amount($totals['total_credit'] ?? 0);

        return $this->json([
            'by_subledger' => $bySubledger,
            'total_count' => $count,
            'total_debit' => $debit,
            'total_credit' => $credit,
            'balance' => round($debit - $credit, 2),
            'page' => $page,
            'count' => count($rows),
            'has_more' => ($page - 1) * $limit + count($rows) < $count,
            'items' => array_map(fn(array $row): array => [
                'account' => $row['account'],
                ...($bySubledger ? ['subledger_account' => $row['subledger_account']] : []),
                'label' => $row['label'],
                'debit' => $this->amount($row['debit']),
                'credit' => $this->amount($row['credit']),
                'balance' => round((float) $row['debit'] - (float) $row['credit'], 2),
            ], $rows),
        ]);
    }
}
