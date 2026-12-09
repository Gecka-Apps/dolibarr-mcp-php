<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\SupplierOrders;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the supplier orders of Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_supplier_orders')]
#[Description('Get a paginated list of supplier (purchase) orders from Dolibarr, optionally filtered by status and by supplier. Use it for overviews and reporting, or to list the orders placed with one supplier whose numeric ID you know.')]
class GetSupplierOrders extends DolibarrTool
{
    /**
     * {@inheritDoc}
     *
     * Up to 24.0.3 the supplierorders list applies the "own third parties
     * only" restriction backwards: it ignores it unless a third party
     * filter is given. On those versions the list is offered only to users
     * who may see every third party; 24.0.4 restricts it in every case.
     */
    public function requiredRights(): array
    {
        return $this->version()->pick([
            '22' => ['fournisseur.commande.lire', self::ALL_THIRD_PARTIES_RIGHT],
            '24.0.4' => ['fournisseur.commande.lire'],
        ]);
    }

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
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->listParameters($schema, 'supplier_order', 'supplier orders'),
            'status' => $schema->string()
                ->enum($this->entity('supplier_order')->statuses())
                ->description('Only orders of this status: draft, validated, approved, running (ordered from the supplier), received_start (partly received), received_end (fully received), cancelled, or refused. Default: every status.'),
            'socid' => $schema->integer()
                ->min(1)
                ->description('Only orders of this supplier (numeric third party ID).'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'supplier_order');

        if ($request->filled('status')) {
            $query['status'] = $request->string('status')->toString();
        }

        if ($request->filled('socid')) {
            $query = $this->withCriteria($query, [$this->thirdPartyCriterion($request->integer('socid'))]);
        }

        return $this->listResponse($request, 'supplier_order', $context->client->list('supplierorders', $query));
    }
}
