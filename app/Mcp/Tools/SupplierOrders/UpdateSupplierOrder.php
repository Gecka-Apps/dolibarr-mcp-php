<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\SupplierOrders;

use App\Dolibarr\DolibarrDates;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use App\Mcp\Tools\WorksOnDocuments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Changes header fields of a draft supplier order.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_supplier_order')]
#[Description('Change the header of a draft supplier (purchase) order: supplier reference, planned delivery date or notes. Fields not given keep their value. An order that is no longer a draft is refused. Returns the updated order.')]
class UpdateSupplierOrder extends DolibarrTool
{
    use WorksOnDocuments;

    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['ref_supplier', 'note_public', 'note_private'];

    /**
     * Fields of the updated order given back.
     */
    private const array RETURNED = [
        'id', 'ref', 'ref_supplier', 'socid', 'status', 'date_creation', 'delivery_date',
        'total_ht', 'total_tva', 'total_ttc', 'note_public', 'note_private',
    ];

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
     * Dolibarr also accepts supplier_order.creer, the right of the new
     * supplier module, which the other supplier order endpoints ignore.
     */
    public function requiredRights(): array
    {
        return ['fournisseur.commande.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->description('Numeric ID of the supplier order to change.')->required(),
            'ref_supplier' => $schema->string()->max(255)->description('New reference of the order on the supplier side.'),
            'delivery_date' => $schema->string()->format('date')->description('New planned delivery date, YYYY-MM-DD.'),
            'note_public' => $schema->string()->description('New note shown on the order document, replacing the current one.'),
            'note_private' => $schema->string()->description('New internal note, replacing the current one.'),
        ];
    }

    /**
     * Check the order is a draft and send the changed fields.
     *
     * Dolibarr rewrites every column of the order on update from what it
     * loaded, and it does not load the validation date: an update of a
     * validated order would erase it.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);

        if ($request->filled('delivery_date')) {
            $payload['delivery_date'] = app(DolibarrDates::class)->timestamp($request->string('delivery_date')->toString());
        }

        if ($payload === []) {
            throw $this->nothingToChange('order_id');
        }

        $id = $request->integer('order_id');
        $this->requireDraft($this->fetchDocument($context, "supplierorders/{$id}"), 'Supplier order');

        $result = $context->client->put("supplierorders/{$id}", $payload);

        if (! is_array($result)) {
            return Response::error("Dolibarr did not update the supplier order {$id}.");
        }

        return $this->json($this->shaper()->shape('supplier_order', $result, self::RETURNED));
    }
}
