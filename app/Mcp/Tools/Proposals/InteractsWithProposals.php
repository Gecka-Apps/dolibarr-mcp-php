<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Proposals;

use App\Dolibarr\Entities\Proposal;
use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use App\Mcp\Tools\WorksOnDocuments;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

/**
 * Reading a proposal, checking its status, and the line arguments shared by
 * the proposal tools.
 *
 * Every proposal endpoint checks that the caller may see the proposal,
 * except the order conversion and the document build: reading the proposal
 * first through GET proposals/{id} applies that check to them too.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait InteractsWithProposals
{
    use WorksOnDocuments;

    /**
     * Proposal as Dolibarr returns it, with its lines.
     *
     * @return array<string, mixed>
     *
     * @throws DolibarrApiException
     */
    protected function fetchProposal(McpContext $context, int $id): array
    {
        return $this->fetchDocument($context, "proposals/{$id}");
    }

    /**
     * Error result unless the proposal has one of the given statuses, null
     * when it has, for an action other than changing a draft.
     *
     * @param  array<string, mixed>  $proposal
     * @param  list<string>  $statuses  Values of Proposal::STATUS_CODES
     */
    protected function refuseUnlessStatus(array $proposal, array $statuses, string $action): ?Response
    {
        $codes = array_flip(Proposal::STATUS_CODES);
        $current = $codes[(int) ($proposal['status'] ?? -99)] ?? (string) ($proposal['status'] ?? 'unknown');

        if (in_array($current, $statuses, true)) {
            return null;
        }

        return Response::error(sprintf(
            'Proposal %s is %s: only a proposal that is %s can %s.',
            $proposal['ref'] ?? $proposal['id'] ?? '?',
            $current,
            implode(' or ', $statuses),
            $action,
        ));
    }

    /**
     * Arguments describing the content of a line. A new line requires its
     * quantity, price and VAT rate, and may name a product; Dolibarr cannot
     * change the product of an existing line.
     *
     * @return array<string, Type>
     */
    protected function lineProperties(JsonSchema $schema, bool $new): array
    {
        $properties = [
            'desc' => $schema->string()->description($new ? 'Line description. Required for a free line, optional with product_id.' : 'New line description'),
            'qty' => $schema->number()->description('Quantity. A quantity of 0 makes the line an option, left out of the totals.')->required($new),
            'subprice' => $schema->number()->description('Unit price excluding tax')->required($new),
            'tva_tx' => $schema->number()->min(0)->max(100)->description('VAT rate in percent, one of the rates defined for the country of the company')->required($new),
            'remise_percent' => $schema->number()->min(0)->max(100)->description($new ? 'Discount on the line, in percent (default: 0)' : 'Discount on the line, in percent'),
        ];

        if ($new) {
            $properties['product_id'] = $schema->integer()->min(1)->description('Numeric Dolibarr ID of the product or service sold on the line. Its type then applies.');
        }

        $properties['product_type'] = $schema->integer()->enum([0, 1])->description($new
            ? 'Type of a free line: 0 for a product, 1 for a service. Required without product_id, refused with it.'
            : 'New type of a free line: 0 for a product, 1 for a service. Refused on a line of a catalogue product.');

        return $properties;
    }

    /**
     * Payloads of new lines from line arguments that follow the rule of
     * document lines, under the names Dolibarr reads.
     *
     * Dolibarr prices a product line with the type of the product but
     * stores the type it is given, 0 by default, so the type of each named
     * product is read and sent.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException when a product is not visible to the caller
     * @throws DolibarrApiException
     */
    protected function newLinePayloads(McpContext $context, array $lines): array
    {
        $types = [];
        $payloads = [];

        foreach ($lines as $line) {
            $payload = ['desc' => '', ...array_intersect_key($line, array_flip(['desc', 'qty', 'subprice', 'tva_tx', 'remise_percent', 'product_type']))];

            if (isset($line['product_id'])) {
                $product = (int) $line['product_id'];
                $types[$product] ??= $this->productType($context, $product);
                $payload['fk_product'] = $product;
                $payload['product_type'] = $types[$product];
            }

            $payloads[] = $payload;
        }

        return $payloads;
    }
}
