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
 * Updates one line of a draft commercial proposal.
 *
 * The line is read from the proposal, which also proves it belongs to it:
 * Dolibarr up to 24.0.1 updates any proposal line by its id, whatever
 * proposal is named in the path. Every field of the current line is sent back with the
 * changes, so nothing falls to a default: for a field it is not given,
 * the API takes the price of the line as its currency price, and the VAT
 * rate alone drops the VAT code.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_proposal_line')]
#[Description('Update a line of a draft commercial proposal and return the updated proposal. Fields left out keep their current value. The product of a line cannot be changed: delete the line and add a new one instead.')]
class UpdateProposalLine extends DolibarrTool
{
    use InteractsWithProposals;

    /**
     * Fields of the current line that Dolibarr reads back on update.
     */
    private const array CARRIED = [
        'desc', 'subprice', 'qty', 'remise_percent', 'tva_tx', 'localtax1_tx', 'localtax2_tx',
        'info_bits', 'special_code', 'fk_parent_line', 'fk_fournprice', 'pa_ht', 'label',
        'product_type', 'date_start', 'date_end', 'array_options', 'fk_unit',
        'multicurrency_subprice', 'rang',
    ];

    /**
     * Arguments that change the line.
     */
    private const array CHANGES = ['desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_type'];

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
            'line_id' => $schema->integer()->min(1)->description('Numeric ID of the line, as get_proposal_by_id lists it.')->required(),
            ...$this->lineProperties($schema, new: false),
        ];
    }

    /**
     * Read the line from the draft proposal and send it back with the
     * changes.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $changes = $request->all(self::CHANGES);

        if ($changes === []) {
            throw $this->nothingToChange('proposal_id', 'line_id');
        }

        $id = $request->integer('proposal_id');
        $lineId = $request->integer('line_id');
        $proposal = $this->fetchProposal($context, $id);
        $this->requireDraft($proposal, 'Proposal');
        $line = $this->documentLine($proposal, $lineId, 'Proposal');

        if (($refused = $this->productTypeChangeError($line, $lineId, $changes)) !== null) {
            return $refused;
        }

        return $this->json($this->shaper()->shape('proposal:standard', $context->client->put("proposals/{$id}/lines/{$lineId}", $this->lineUpdatePayload($line, self::CARRIED, $changes))));
    }
}
