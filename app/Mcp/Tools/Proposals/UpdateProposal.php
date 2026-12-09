<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Proposals;

use App\Dolibarr\DolibarrDates;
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
 * Updates the header of a draft commercial proposal.
 *
 * Dolibarr updates the header of a proposal in any status, so the status
 * is read first. Fields left out keep their value.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_proposal')]
#[Description('Update the header of a draft commercial proposal (date, project, payment mode, public note) and return the updated proposal. Fields left out keep their value. Only draft proposals can be edited.')]
class UpdateProposal extends DolibarrTool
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
            'date' => $schema->string()->format('date')->description('Proposal date, YYYY-MM-DD. The validity end date moves with it, by the validity duration configured in Dolibarr.'),
            'project_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the project to link the proposal to'),
            'payment_mode_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the payment mode'),
            'note_public' => $schema->string()->description('Public note, printed on the proposal. Replaces the current one.'),
        ];
    }

    /**
     * Check the proposal is a draft, then send the given fields under the
     * names Dolibarr reads.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = [];

        if ($request->filled('date')) {
            $payload['date'] = app(DolibarrDates::class)->timestamp($request->string('date')->toString());
        }

        if ($request->filled('project_id')) {
            $payload['fk_project'] = $request->integer('project_id');
        }

        if ($request->filled('payment_mode_id')) {
            $payload['mode_reglement_id'] = $request->integer('payment_mode_id');
        }

        if ($request->has('note_public')) {
            $payload['note_public'] = $request->string('note_public')->toString();
        }

        if ($payload === []) {
            throw $this->nothingToChange('proposal_id');
        }

        $id = $request->integer('proposal_id');
        $this->requireDraft($this->fetchProposal($context, $id), 'Proposal');

        return $this->json($this->shaper()->shape('proposal:standard', $context->client->put("proposals/{$id}", $payload)));
    }
}
