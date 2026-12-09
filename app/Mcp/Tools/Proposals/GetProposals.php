<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Proposals;

use App\Dolibarr\Entities\Proposal;
use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the commercial proposals of Dolibarr.
 *
 * The proposal list has no native status filter, and its thirdparty_ids
 * parameter lifts the restriction of a user who sees only their own third
 * parties, so both filters are criteria on t.fk_statut and t.fk_soc, built
 * from validated values, which that restriction still bounds.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_proposals')]
#[Description('Get a paginated list of commercial proposals (quotes) from Dolibarr, optionally filtered by status and by customer. Use get_proposal_by_id for the lines of one proposal.')]
class GetProposals extends DolibarrTool
{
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
    public function requiredRights(): array
    {
        return ['propal.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->listParameters($schema, 'proposal', 'proposals'),
            'status' => $schema->string()
                ->enum($this->entity('proposal')->statuses())
                ->description('Only proposals of this status: draft, validated (open, sent to the customer), signed (accepted), not_signed (refused) or billed. Default: every status.'),
            'socid' => $schema->integer()
                ->min(1)
                ->description('Only the proposals of this customer (numeric third party ID).'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $criteria = [];

        if ($request->filled('status')) {
            $criteria[] = $this->statusCriterion(Proposal::STATUS_CODES, $request->string('status')->toString());
        }

        if ($request->filled('socid')) {
            $criteria[] = $this->thirdPartyCriterion($request->integer('socid'));
        }

        $query = $this->withCriteria($this->listQuery($request, 'proposal'), $criteria);

        return $this->listResponse($request, 'proposal', $context->client->list('proposals', $query));
    }
}
