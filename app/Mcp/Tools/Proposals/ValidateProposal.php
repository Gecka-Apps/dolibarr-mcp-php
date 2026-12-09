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
 * Validates a draft commercial proposal, which gives it its definitive
 * reference.
 *
 * Dolibarr reports success for a proposal that is neither a draft nor
 * validated, running its validation triggers without changing it, and
 * validates a proposal without lines, which its user interface refuses:
 * both are checked first.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('validate_proposal')]
#[Description('Validate a draft commercial proposal: Dolibarr assigns its definitive reference and opens it, ready to be sent to the customer. The proposal must have at least one line. Returns the validated proposal.')]
class ValidateProposal extends DolibarrTool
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
        ];
    }

    /**
     * Check the proposal is a draft with lines, then validate it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('proposal_id');
        $proposal = $this->fetchProposal($context, $id);
        $refusal = $this->refuseUnlessStatus($proposal, ['draft'], 'be validated');

        if ($refusal !== null) {
            return $refusal;
        }

        if (($proposal['lines'] ?? []) === []) {
            return Response::error("Proposal {$id} has no lines: add at least one before validating it.");
        }

        return $this->json($this->shaper()->shape('proposal:standard', $context->client->post("proposals/{$id}/validate")));
    }
}
