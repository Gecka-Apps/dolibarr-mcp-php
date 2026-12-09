<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Analytics;

use App\Dolibarr\Contracts\SqlGateway;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Totals customer invoices per month or year, from the Dolibarr database,
 * with the selection rules of the Dolibarr invoice statistics.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_sales_summary')]
#[Description('Get a sales summary with totals grouped by month or year over the last months, up to today, read from the Dolibarr database. Shows number of invoices, customers, and revenue per period; a period without invoices has zero totals, and a period the window only partly covers is marked partial. Figures follow the Dolibarr invoice statistics: every customer invoice past draft, credit notes (negative amounts) and invoices abandoned for any other reason included, invoices abandoned because another invoice replaced them left out; deposit invoices are included unless Dolibarr is set to treat deposits as mere payments, which includes_deposits tells. Proforma invoices are left out.')]
class GetSalesSummary extends DolibarrTool
{
    use SalesStatistics;

    /**
     * Longest window, in months.
     */
    private const MAX_MONTHS = 240;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Sql;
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
            'period_months' => $schema->integer()
                ->min(1)
                ->max(self::MAX_MONTHS)
                ->description(sprintf('Number of months to look back from today, from 1 to %d (default: 12)', self::MAX_MONTHS))
                ->default(12),
            'group_by' => $schema->string()
                ->enum(['month', 'year'])
                ->description('Group results by month or year (default: month)')
                ->default('month'),
        ];
    }

    /**
     * Aggregate the invoices counted as sales over the window, listing
     * every period it touches, the most recent first.
     *
     * The date format is inlined from a fixed pair rather than bound:
     * with native prepared statements, two placeholders in SELECT and
     * GROUP BY are distinct expressions to ONLY_FULL_GROUP_BY.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $sql = app(SqlGateway::class);

        $months = $request->integer('period_months', 12);
        $groupBy = $request->string('group_by', 'month')->toString();
        $format = $groupBy === 'year' ? '%Y' : '%Y-%m';

        [$from, $to] = $this->window($months);
        [$conditions, $bindings, $deposits] = $this->salesConditions($sql, $from, $to);

        $rows = $sql->select(<<<SQL
            SELECT
                DATE_FORMAT(f.datef, '{$format}') AS period,
                COUNT(*) AS nb_invoices,
                COUNT(DISTINCT f.fk_soc) AS nb_customers,
                ROUND(SUM(f.total_ht), 2) AS total_ht,
                ROUND(SUM(f.total_tva), 2) AS total_tva,
                ROUND(SUM(f.total_ttc), 2) AS total_ttc
            FROM {$sql->prefix()}facture f
            WHERE {$conditions}
            GROUP BY period
            SQL, $bindings);

        $totals = array_column($rows, null, 'period');
        $items = array_map(fn(array $period): array => [
            'period' => $period['period'],
            'partial' => $period['partial'],
            'nb_invoices' => (int) ($totals[$period['period']]['nb_invoices'] ?? 0),
            'nb_customers' => (int) ($totals[$period['period']]['nb_customers'] ?? 0),
            'total_ht' => round((float) ($totals[$period['period']]['total_ht'] ?? 0), 2),
            'total_tva' => round((float) ($totals[$period['period']]['total_tva'] ?? 0), 2),
            'total_ttc' => round((float) ($totals[$period['period']]['total_ttc'] ?? 0), 2),
        ], $this->periods($from, $to, $groupBy));

        return $this->json([
            'period_months' => $months,
            'group_by' => $groupBy,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'includes_deposits' => $deposits,
            'count' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * Months or years the window touches, the most recent first, each
     * flagged partial when the window does not cover it whole.
     *
     * @return list<array{period: string, partial: bool}>
     */
    private function periods(CarbonImmutable $from, CarbonImmutable $to, string $groupBy): array
    {
        $periods = [];

        for ($start = $to->startOf($groupBy); $start->endOf($groupBy)->gte($from); $start = $start->sub($groupBy, 1)) {
            $periods[] = [
                'period' => $start->format($groupBy === 'year' ? 'Y' : 'Y-m'),
                'partial' => $start->lt($from) || $start->endOf($groupBy)->startOfDay()->gt($to),
            ];
        }

        return $periods;
    }
}
