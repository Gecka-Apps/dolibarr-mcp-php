<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Accounting;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\DolibarrDates;
use App\Mcp\McpContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists general ledger entries with the totals of the whole selection.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_ledger_entries')]
#[Description('List general ledger entries (Dolibarr double-entry accounting), read from the Dolibarr database, filtered by period, account, subledger account, journal, transaction number or text. Returns one page of entries, oldest first unless sortorder is DESC, plus the entry count, total debit, total credit and balance of the whole selection; has_more tells whether further pages exist. Every entry is returned whether or not it is validated (locked) in Dolibarr: validated and date_validated tell. The ledger can hold tens of thousands of entries: give a period or an account. Journal codes come from get_accounting_journals, account numbers from get_chart_of_accounts.')]
class GetLedgerEntries extends LedgerTool
{
    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->periodParameters($schema, '411'),
            'subledger_account' => $schema->string()
                ->max(32)
                ->description('Subledger (customer or supplier) account number or prefix'),
            ...$this->journalParameter($schema),
            'piece_num' => $schema->integer()
                ->min(1)
                ->description('Accounting transaction number: every entry of one transaction'),
            'query' => $schema->string()
                ->max(255)
                ->description('Text contained in the operation label or the document reference, taken literally'),
            'sortorder' => $schema->string()
                ->enum(['ASC', 'DESC'])
                ->description('Order of document date, then transaction number (default: ASC)'),
            ...$this->pageParameters($schema, 'entries'),
        ];
    }

    /**
     * Count and total the selection, then read the requested page.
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
        $order = $request->string('sortorder', 'ASC')->toString() === 'DESC' ? 'DESC' : 'ASC';

        $totals = $sql->select(<<<SQL
            SELECT
                COUNT(*) AS total_count,
                ROUND(COALESCE(SUM(t.debit), 0), 2) AS total_debit,
                ROUND(COALESCE(SUM(t.credit), 0), 2) AS total_credit
            FROM {$sql->prefix()}accounting_bookkeeping t
            WHERE {$where}
            SQL, $bindings)[0] ?? [];

        $rows = $sql->select(<<<SQL
            SELECT
                t.rowid AS id,
                t.piece_num,
                t.doc_date,
                t.code_journal AS journal,
                t.numero_compte AS account,
                t.label_compte AS account_label,
                t.subledger_account,
                t.subledger_label,
                t.doc_type,
                t.doc_ref,
                t.label_operation AS label,
                t.debit,
                t.credit,
                t.lettering_code,
                t.date_validated
            FROM {$sql->prefix()}accounting_bookkeeping t
            WHERE {$where}
            ORDER BY t.doc_date {$order}, t.piece_num {$order}, t.rowid {$order}
            LIMIT ? OFFSET ?
            SQL, [...$bindings, $limit, ($page - 1) * $limit]);

        $count = (int) ($totals['total_count'] ?? 0);
        $debit = $this->amount($totals['total_debit'] ?? 0);
        $credit = $this->amount($totals['total_credit'] ?? 0);

        return $this->json([
            'total_count' => $count,
            'total_debit' => $debit,
            'total_credit' => $credit,
            'balance' => round($debit - $credit, 2),
            'page' => $page,
            'count' => count($rows),
            'has_more' => ($page - 1) * $limit + count($rows) < $count,
            'items' => array_map($this->entry(...), $rows),
        ]);
    }

    /**
     * One ledger entry. date_validated is a DATETIME written in the time
     * zone of the Dolibarr server, a zero date meaning none.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function entry(array $row): array
    {
        $validated = $row['date_validated'] ?? null;
        $validated = $validated === null || str_starts_with((string) $validated, '0000') ? null : (string) $validated;
        $zone = app(DolibarrDates::class)->timezone;

        return [
            'id' => (int) $row['id'],
            'piece_num' => (int) $row['piece_num'],
            'doc_date' => substr((string) $row['doc_date'], 0, 10),
            'journal' => $row['journal'],
            'account' => $row['account'],
            'account_label' => $row['account_label'],
            'subledger_account' => $row['subledger_account'] === '' ? null : $row['subledger_account'],
            'subledger_label' => $row['subledger_label'] === '' ? null : $row['subledger_label'],
            'doc_type' => $row['doc_type'] === '' ? null : $row['doc_type'],
            'doc_ref' => $row['doc_ref'],
            'label' => $row['label'],
            'debit' => $this->amount($row['debit']),
            'credit' => $this->amount($row['credit']),
            'lettering_code' => $row['lettering_code'] === '' ? null : $row['lettering_code'],
            'validated' => $validated !== null,
            'date_validated' => $validated === null ? null : CarbonImmutable::parse($validated, $zone)->format('Y-m-d\TH:i:sP'),
        ];
    }
}
