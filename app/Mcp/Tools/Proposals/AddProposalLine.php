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
 * Adds one line to a draft commercial proposal.
 *
 * The singular POST {id}/line route takes one line. Dolibarr inserts a
 * line at its rank and moves down the lines from that position, counted
 * in lines, when the rank is within their number.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('add_proposal_line')]
#[Description('Add a line to a draft commercial proposal and return the ID of the new line. The line is either a product or service of the catalogue (product_id) or a free line (desc and product_type). The line goes last unless a position is given.')]
class AddProposalLine extends DolibarrTool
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
        return ['propal.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_id' => $schema->integer()->min(1)->description('Exact numeric Dolibarr proposal ID.')->required(),
            ...$this->lineProperties($schema, new: true),
            'rang' => $schema->integer()->min(1)->description('Position of the line, from 1; the lines from that position move down. Default: after the last line.'),
        ];
    }

    /**
     * Check the proposal is a draft, then add the line.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if (($error = $this->lineRuleError($request->all())) !== null) {
            return Response::error($error);
        }

        $id = $request->integer('proposal_id');
        $proposal = $this->fetchProposal($context, $id);
        $this->requireDraft($proposal, 'Proposal');

        $payload = $this->newLinePayloads($context, [$request->all()])[0];
        $payload['rang'] = $request->integer('rang', $this->nextLineRank($proposal));

        return $this->json(['line_id' => $this->createdId($context->client->post("proposals/{$id}/line", $payload))]);
    }
}
