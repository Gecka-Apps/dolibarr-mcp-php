<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Proposals;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Creates a draft customer order from a signed commercial proposal.
 *
 * The conversion lives on the orders API, which never checks the status
 * of the proposal, nor up to 24.0.1 that the caller may see it: the
 * proposal is read first, through the proposals API that does.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('convert_proposal_to_order')]
#[Description('Create a draft customer order from a signed commercial proposal, copying its customer, lines and terms, and linked to it. Returns the new order (ID, reference, totals). Each call creates another order.')]
class ConvertProposalToOrder extends DolibarrTool
{
    use InteractsWithProposals;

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
        return ['propal.lire', 'commande.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_id' => $schema->integer()->min(1)->description('Exact numeric Dolibarr proposal ID.')->required(),
        ];
    }

    /**
     * Check the proposal is signed, then create the order.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('proposal_id');
        $refusal = $this->refuseUnlessStatus($this->fetchProposal($context, $id), ['signed'], 'be converted to an order');

        if ($refusal !== null) {
            return $refusal;
        }

        return $this->json($this->shaper()->shape('order', $context->client->post("orders/createfromproposal/{$id}")));
    }
}
