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
 * Creates a draft commercial proposal, with its lines when given.
 *
 * Dolibarr inserts the lines given with the proposal in the same
 * transaction, so a refused line leaves no proposal behind.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_proposal')]
#[Description('Create a draft commercial proposal (quote) for a third party and return its ID. Lines can be passed inline or added afterwards with add_proposal_line. The validity end date follows from the date and the validity duration configured in Dolibarr.')]
class CreateProposal extends DolibarrTool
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
            'socid' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the customer (third party) the proposal is for')->required(),
            'date' => $schema->string()->format('date')->description('Proposal date, YYYY-MM-DD')->required(),
            'project_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the project to link the proposal to'),
            'payment_mode_id' => $schema->integer()->min(1)->description('Numeric Dolibarr ID of the payment mode'),
            'note_public' => $schema->string()->description('Public note, printed on the proposal'),
            'lines' => $schema->array()
                ->items($schema->object($this->lineProperties($schema, new: true))->withoutAdditionalProperties())
                ->description('Lines of the proposal, in order'),
        ];
    }

    /**
     * Create the proposal and return the identifier Dolibarr assigns.
     *
     * Dolibarr checks access to the third party from 23.0.3 only.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $lines = array_values($request->array('lines'));

        if (($refused = $this->inlineLinesError($lines)) !== null) {
            return $refused;
        }

        $customer = $request->integer('socid');
        $this->requireVisibleThirdParty($context, $customer, '23.0.3');

        $payload = [
            'socid' => $customer,
            'date' => app(DolibarrDates::class)->timestamp($request->string('date')->toString()),
        ];

        if ($request->filled('project_id')) {
            $payload['fk_project'] = $request->integer('project_id');
        }

        if ($request->filled('payment_mode_id')) {
            $payload['mode_reglement_id'] = $request->integer('payment_mode_id');
        }

        if ($request->has('note_public')) {
            $payload['note_public'] = $request->string('note_public')->toString();
        }

        if ($lines !== []) {
            $payload['lines'] = $this->withInlineRanks($this->newLinePayloads($context, $lines));
        }

        return $this->json(['id' => $this->createdId($context->client->post('proposals', $payload))]);
    }
}
