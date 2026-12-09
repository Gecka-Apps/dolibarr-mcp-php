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
 * Reads one commercial proposal with its lines.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_proposal_by_id')]
#[Description('Get the details of exactly one commercial proposal (quote) by numeric ID, including its lines. Use this only when you already know the internal Dolibarr proposal_id. Do not pass the proposal reference here.')]
class GetProposalById extends DolibarrTool
{
    use InteractsWithProposals;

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
            'proposal_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr proposal ID.')
                ->required(),
            ...$this->detailParameters($schema, 'proposal'),
        ];
    }

    /**
     * Fetch the proposal, which Dolibarr returns with its lines.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $proposal = $this->fetchProposal($context, $request->integer('proposal_id'));
        $this->refuseUnknownFields($this->fields($request), [$proposal]);

        return $this->json($this->shaper()->shape('proposal:full', $proposal, $this->fields($request)));
    }
}
