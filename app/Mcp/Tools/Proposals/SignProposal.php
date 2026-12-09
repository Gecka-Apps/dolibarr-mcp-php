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
 * Closes a validated commercial proposal as signed or not signed.
 *
 * Dolibarr closes a proposal in any status, a draft or a billed one
 * included, so the status is read first.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('sign_proposal')]
#[Description('Record the answer of the customer to a validated commercial proposal: signed (accepted, the third party becomes a customer) or not_signed (refused). Optional notes are appended to the current ones. Returns the closed proposal.')]
class SignProposal extends DolibarrTool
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
            'outcome' => $schema->string()->enum(['signed', 'not_signed'])->description('signed when the customer accepted the proposal, not_signed when they refused it')->required(),
            'note_private' => $schema->string()->description('Text appended to the private note'),
            'note_public' => $schema->string()->description('Text appended to the public note, printed on the proposal'),
        ];
    }

    /**
     * Check the proposal is validated, then close it.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('proposal_id');
        $refusal = $this->refuseUnlessStatus($this->fetchProposal($context, $id), ['validated'], 'be signed or refused');

        if ($refusal !== null) {
            return $refusal;
        }

        $payload = [
            'status' => Proposal::STATUS_CODES[$request->string('outcome')->toString()],
            ...$request->all(['note_private', 'note_public']),
        ];

        return $this->json($this->shaper()->shape('proposal:standard', $context->client->post("proposals/{$id}/close", $payload)));
    }
}
