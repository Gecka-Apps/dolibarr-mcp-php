<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Proposals;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Deletes one line of a draft commercial proposal.
 *
 * The line is looked up in the proposal first: Dolibarr refuses a line of
 * another proposal, but up to 24.0.1 leaves its transaction open when it
 * does.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_proposal_line')]
#[Description('Permanently delete a line of a draft commercial proposal. Returns the deleted line and the proposal as it is afterwards.')]
class DeleteProposalLine extends DolibarrTool
{
    use InteractsWithProposals;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Delete;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['propal.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_id' => $schema->integer()->min(1)->description('Exact numeric Dolibarr proposal ID.')->required(),
            'line_id' => $schema->integer()->min(1)->description('Numeric ID of the line, as get_proposal_by_id lists it.')->required(),
        ];
    }

    /**
     * Check the line belongs to the draft proposal, then delete it.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('proposal_id');
        $lineId = $request->integer('line_id');
        $proposal = $this->fetchProposal($context, $id);
        $this->requireDraft($proposal, 'Proposal');
        $line = $this->documentLine($proposal, $lineId, 'Proposal');

        $after = $context->client->delete("proposals/{$id}/lines/{$lineId}");

        return $this->json([
            'deleted_line' => $this->shapeLine('proposal', $line),
            'proposal' => $this->shaper()->shape('proposal:standard', $after),
        ]);
    }
}
