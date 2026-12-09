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
 * Deletes a commercial proposal with its lines.
 *
 * Dolibarr deletes a proposal in any status, as its user interface does
 * for a user holding the delete right. Its API answers success even when
 * the deletion fails, so the proposal is read again afterwards.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_proposal')]
#[Description('Permanently delete a commercial proposal (quote) and its lines, whatever its status, including a signed one. This cannot be undone. Returns the reference, customer and status of the deleted proposal.')]
class DeleteProposal extends DolibarrTool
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
        return ['propal.supprimer'];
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
     * Read the proposal, delete it and check it is gone.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('proposal_id');
        $proposal = $this->fetchProposal($context, $id);
        $this->deleteAndConfirm($context, "proposals/{$id}", "proposal {$id}");

        return $this->json(['deleted' => $this->deletedDocument($proposal)]);
    }
}
