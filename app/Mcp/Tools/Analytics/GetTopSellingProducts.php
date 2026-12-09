<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Analytics;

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
 * Ranks the products and services of customer invoice lines by quantity
 * sold or by revenue, from the Dolibarr database, with the invoice
 * selection of the Dolibarr invoice statistics.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_top_selling_products')]
#[Description('Get the best selling products and services over the last months up to today, ranked by quantity sold or by revenue, read from the Dolibarr database. Can be filtered by product category. Counts the invoice lines linked to a product, with the invoices of the Dolibarr invoice statistics: every customer invoice past draft, invoices abandoned for any other reason included, invoices abandoned because another invoice replaced them left out; credit notes subtract their quantities and amounts; deposit invoices are included unless Dolibarr is set to treat deposits as mere payments, which includes_deposits tells, and a deposit invoice carrying product lines then counts those products as well as the final invoice does. Proforma invoices are left out. has_more tells whether more products sold in the period.')]
class GetTopSellingProducts extends DolibarrTool
{
    use SalesStatistics;

    /**
     * Longest window, in months.
     */
    private const MAX_MONTHS = 240;

    /**
     * Ranking expression of each sort_by value.
     */
    private const RANKINGS = [
        'quantity' => 'qty_sold',
        'revenue' => 'total_ht',
    ];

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
            'sort_by' => $schema->string()
                ->enum(array_keys(self::RANKINGS))
                ->description('Rank by quantity sold or by revenue excluding tax (default: quantity)')
                ->default('quantity'),
            'category_id' => $schema->integer()
                ->min(1)
                ->description('Only the products of this product category (not its subcategories)'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->description(sprintf('Number of products to return, from 1 to %d (default: %d)', self::MAX_LIMIT, self::DEFAULT_LIMIT))
                ->default(self::DEFAULT_LIMIT),
        ];
    }

    /**
     * Aggregate the product lines of the invoices counted as sales over
     * the window, reading one product more than asked to tell whether the
     * ranking goes on.
     *
     * The join order is fixed, invoices first: they are narrowed by the
     * date index, while the optimizer may start from the products and
     * then read every invoice line through its product index, which takes
     * minutes on a large database.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $sql = app(SqlGateway::class);
        $prefix = $sql->prefix();

        $months = $request->integer('period_months', 12);
        $sortBy = $request->string('sort_by', 'quantity')->toString();
        $limit = $request->integer('limit', self::DEFAULT_LIMIT);
        $category = $request->filled('category_id') ? $request->integer('category_id') : null;

        [$from, $to] = $this->window($months);
        [$conditions, $bindings, $deposits] = $this->salesConditions($sql, $from, $to);

        if ($category !== null) {
            $conditions .= " AND EXISTS (SELECT 1 FROM {$prefix}categorie_product cp WHERE cp.fk_product = p.rowid AND cp.fk_categorie = ?)";
            $bindings[] = $category;
        }

        $ranking = self::RANKINGS[$sortBy] ?? 'qty_sold';

        $rows = $sql->select(<<<SQL
            SELECT STRAIGHT_JOIN
                p.rowid AS id,
                p.ref,
                p.label,
                p.fk_product_type,
                SUM(CASE WHEN f.type = 2 THEN -fd.qty ELSE fd.qty END) AS qty_sold,
                COUNT(DISTINCT f.rowid) AS nb_invoices,
                SUM(fd.total_ht) AS total_ht,
                SUM(fd.total_ttc) AS total_ttc
            FROM {$prefix}facture f
            JOIN {$prefix}facturedet fd ON fd.fk_facture = f.rowid
            JOIN {$prefix}product p ON p.rowid = fd.fk_product
            WHERE {$conditions}
            GROUP BY p.rowid, p.ref, p.label, p.fk_product_type
            ORDER BY {$ranking} DESC, p.rowid
            LIMIT ?
            SQL, [...$bindings, $limit + 1]);

        $items = array_map(fn(array $row): array => [
            'id' => (int) $row['id'],
            'ref' => $row['ref'],
            'label' => $row['label'],
            'type' => match ((int) $row['fk_product_type']) {
                0 => 'product',
                1 => 'service',
                default => (string) $row['fk_product_type'],
            },
            'qty_sold' => round((float) $row['qty_sold'], 4),
            'nb_invoices' => (int) $row['nb_invoices'],
            'total_ht' => round((float) $row['total_ht'], 2),
            'total_ttc' => round((float) $row['total_ttc'], 2),
        ], array_slice($rows, 0, $limit));

        return $this->json([
            'period_months' => $months,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'sort_by' => $sortBy,
            'category_id' => $category,
            'includes_deposits' => $deposits,
            'count' => count($items),
            'has_more' => count($rows) > $limit,
            'items' => $items,
        ]);
    }
}
