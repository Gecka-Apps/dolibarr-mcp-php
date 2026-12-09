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
 * Lists the products whose physical stock is below their stock alert
 * threshold, with the condition and the rights of the Dolibarr stock alert
 * box.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_low_stock_products')]
#[Description('List the products (not services) whose physical stock is below their stock alert threshold, as the Dolibarr stock alert does, read from the Dolibarr database, the largest shortfall first. A product without a threshold above zero never appears; one with no stock at all appears when its threshold is above zero. stock_reel is the total over every warehouse, seuil_stock_alerte the product-wide threshold (per-warehouse limits are not considered), desiredstock the desired stock. Returns one page with the product count; has_more tells whether further pages exist.')]
class GetLowStockProducts extends DolibarrTool
{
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
        return ['produit.lire', 'stock.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->description(sprintf('Maximum number of products to return, from 1 to %d (default: %d)', self::MAX_LIMIT, self::DEFAULT_LIMIT))
                ->default(self::DEFAULT_LIMIT),
            'page' => $schema->integer()
                ->min(1)
                ->max(self::MAX_PAGE)
                ->description('Page number, from 1 (default: 1)')
                ->default(1),
        ];
    }

    /**
     * Sum the stock of each product over the warehouses of the entity and
     * keep the products below their threshold.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $sql = app(SqlGateway::class);
        $prefix = $sql->prefix();

        $limit = $request->integer('limit', self::DEFAULT_LIMIT);
        $page = $request->integer('page', 1);

        $source = <<<SQL
            FROM {$prefix}product p
            LEFT JOIN (
                SELECT ps.fk_product, SUM(ps.reel) AS reel
                FROM {$prefix}product_stock ps
                JOIN {$prefix}entrepot e ON e.rowid = ps.fk_entrepot
                WHERE e.entity = ?
                GROUP BY ps.fk_product
            ) s ON s.fk_product = p.rowid
            WHERE p.entity = ?
              AND p.fk_product_type = 0
              AND p.seuil_stock_alerte > 0
              AND COALESCE(s.reel, 0) < p.seuil_stock_alerte
            SQL;
        $bindings = [$sql->entity(), $sql->entity()];

        $count = (int) ($sql->select("SELECT COUNT(*) AS total_count {$source}", $bindings)[0]['total_count'] ?? 0);

        $rows = $sql->select(<<<SQL
            SELECT
                p.rowid AS id,
                p.ref,
                p.label,
                COALESCE(s.reel, 0) AS stock_reel,
                p.seuil_stock_alerte,
                p.desiredstock,
                p.tosell,
                p.tobuy
            {$source}
            ORDER BY COALESCE(s.reel, 0) - p.seuil_stock_alerte, p.ref
            LIMIT ? OFFSET ?
            SQL, [...$bindings, $limit, ($page - 1) * $limit]);

        return $this->json([
            'total_count' => $count,
            'page' => $page,
            'count' => count($rows),
            'has_more' => ($page - 1) * $limit + count($rows) < $count,
            'items' => array_map(fn(array $row): array => [
                'id' => (int) $row['id'],
                'ref' => $row['ref'],
                'label' => $row['label'],
                'stock_reel' => (float) $row['stock_reel'],
                'seuil_stock_alerte' => (float) $row['seuil_stock_alerte'],
                'desiredstock' => $row['desiredstock'] === null ? null : (float) $row['desiredstock'],
                'tosell' => (bool) $row['tosell'],
                'tobuy' => (bool) $row['tobuy'],
            ], $rows),
        ]);
    }
}
