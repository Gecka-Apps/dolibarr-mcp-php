<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Orders;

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
 * Changes header fields of a draft customer order.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_order')]
#[Description('Change the header of a draft customer order: order date, planned delivery date, customer reference or notes. Fields not given keep their value. A validated, closed or cancelled order is refused. Lines are changed with update_order_line. Returns the updated order.')]
class UpdateOrder extends DolibarrTool
{
    use WorksOnDocuments;

    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['ref_client', 'note_public', 'note_private'];

    /**
     * Fields of the updated order given back.
     */
    private const array RETURNED = [
        'id', 'ref', 'ref_client', 'socid', 'status', 'date', 'delivery_date',
        'total_ht', 'total_tva', 'total_ttc', 'note_public', 'note_private', 'date_modification',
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
     */
    public function requiredRights(): array
    {
        return ['commande.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'order_id' => $schema->integer()->min(1)->description('Numeric ID of the order to change.')->required(),
            'date' => $schema->string()->format('date')->description('New order date, YYYY-MM-DD.'),
            'delivery_date' => $schema->string()->format('date')->description('New planned delivery date, YYYY-MM-DD.'),
            'ref_client' => $schema->string()->max(255)->description('New reference of the order on the customer side.'),
            'note_public' => $schema->string()->description('New note shown on the order document, replacing the current one.'),
            'note_private' => $schema->string()->description('New internal note, replacing the current one.'),
        ];
    }

    /**
     * Check the order is a draft and send the changed fields.
     *
     * Dolibarr itself updates any order whatever its status. Its update
     * writes the order date from date_commande and ignores "date".
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $request->all(self::PASSTHROUGH);
        $dates = app(DolibarrDates::class);

        if ($request->filled('date')) {
            $payload['date_commande'] = $dates->timestamp($request->string('date')->toString());
        }

        if ($request->filled('delivery_date')) {
            $payload['delivery_date'] = $dates->timestamp($request->string('delivery_date')->toString());
        }

        if ($payload === []) {
            throw $this->nothingToChange('order_id');
        }

        $id = $request->integer('order_id');
        $this->requireDraft($this->fetchDocument($context, "orders/{$id}"), 'Order');

        return $this->json($this->shaper()->shape('order', $context->client->put("orders/{$id}", $payload), self::RETURNED));
    }
}
