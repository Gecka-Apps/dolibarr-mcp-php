<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

/**
 * Behaviour shared by the tools that change a commercial document with
 * lines: customer invoices, customer orders, supplier orders and
 * proposals. Status 0 is the draft of each of them.
 *
 * Their endpoints change a document whatever its status, and change any
 * line id they are given, even one of another document, so the document
 * is read first: it proves the status and that the line is one of its own.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait WorksOnDocuments
{
    /**
     * A document with its lines, as Dolibarr returns it.
     *
     * @param  string  $path  Path of the document ("invoices/12")
     * @return array<string, mixed>
     *
     * @throws DolibarrApiException
     */
    protected function fetchDocument(McpContext $context, string $path): array
    {
        $document = $context->client->get($path);

        return is_array($document) ? $document : [];
    }

    /**
     * Refuse a document that is not a draft.
     *
     * @param  array<string, mixed>  $document
     * @param  string  $noun  The document as the error names it ("Invoice")
     *
     * @throws ValidationException
     */
    protected function requireDraft(array $document, string $noun): void
    {
        if ((string) ($document['status'] ?? '') === '0') {
            return;
        }

        throw ValidationException::withMessages([
            'status' => sprintf(
                '%s %s is not a draft (status %s): only a draft can be changed.',
                $noun,
                $document['ref'] ?? $document['id'] ?? '?',
                $document['status'] ?? 'unknown',
            ),
        ]);
    }

    /**
     * The line of a document with the given id.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     *
     * @throws ValidationException when the document has no such line
     */
    protected function documentLine(array $document, int $lineId, string $noun): array
    {
        foreach ($document['lines'] ?? [] as $line) {
            if (is_array($line) && (int) ($line['id'] ?? $line['rowid'] ?? 0) === $lineId) {
                return $line;
            }
        }

        throw ValidationException::withMessages([
            'line_id' => sprintf('%s %s has no line %d.', $noun, $document['ref'] ?? $document['id'] ?? '?', $lineId),
        ]);
    }

    /**
     * Rank that puts a new line after the lines of a document.
     *
     * Dolibarr moves down the lines from the rank of a new line when that
     * rank does not exceed their number. Up to 23.0.3, lines created with
     * their document through the API without a rank all sit at rank 0,
     * which defeats both a rank left out and Dolibarr's own "after the last
     * one". The rank is past both the number of lines and their highest rank.
     *
     * @param  array<string, mixed>  $document
     */
    protected function nextLineRank(array $document): int
    {
        $lines = array_filter($document['lines'] ?? [], is_array(...));
        $ranks = array_map(fn(array $line): int => (int) ($line['rang'] ?? 0), $lines);

        return max([count($lines), ...$ranks]) + 1;
    }

    /**
     * Lines sent with a new document, each with the rank that keeps the
     * order given.
     *
     * Without a rank the lines all get rank 0 up to 23.0.3, sorted in no
     * defined order. While inserting them, Dolibarr counts the lines given
     * plus those already inserted, and moves down the inserted ones when a
     * new rank is within that count (invoices up to 24.0.2, proposals and
     * supplier orders up to 24.0.4): ranks n + 1 to 2n for n lines escape it.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    protected function withInlineRanks(array $lines): array
    {
        $count = count($lines);

        return array_map(
            fn(array $line, int $index): array => [...$line, 'rang' => $count + $index + 1],
            $lines,
            array_keys($lines),
        );
    }

    /**
     * Payload of a line update: every field the endpoint reads, taken from
     * the current line, with the changes applied.
     *
     * The line update of Dolibarr replaces each field it reads, an absent
     * one with its empty value. The VAT code of the line travels with its
     * rate, as "rate (code)", unless a new rate is given. A new unit price
     * sends a currency price of 0, which Dolibarr then derives from it.
     *
     * @param  array<string, mixed>  $line  Current line, as Dolibarr returns it
     * @param  list<string>  $carried  Fields the line endpoint reads
     * @param  array<string, mixed>  $changes  New values, under the names of the endpoint
     * @return array<string, mixed>
     */
    protected function lineUpdatePayload(array $line, array $carried, array $changes): array
    {
        $payload = ['price_base_type' => 'HT'];

        foreach ($carried as $field) {
            $payload[$field] = $line[$field] ?? null;
        }

        foreach (['date_start', 'date_end'] as $field) {
            if (array_key_exists($field, $payload)) {
                $value = $payload[$field];
                $payload[$field] = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
            }
        }

        $vatCode = (string) ($line['vat_src_code'] ?? '');

        if (! array_key_exists('tva_tx', $changes) && $vatCode !== '' && isset($payload['tva_tx'])) {
            $payload['tva_tx'] = "{$payload['tva_tx']} ({$vatCode})";
        }

        if (array_key_exists('subprice', $changes)) {
            $payload['multicurrency_subprice'] = 0;
        }

        return [...$payload, ...$changes];
    }

    /**
     * Why line arguments break the rule of document lines, null when they
     * follow it.
     *
     * A free line, without product_id, needs its description and its
     * type. A line of a catalogue product takes the type of the product,
     * so product_type is refused with product_id.
     *
     * @param  array<string, mixed>  $line  Line arguments, as validated
     */
    protected function lineRuleError(array $line): ?string
    {
        $hasProduct = isset($line['product_id']);

        if (! $hasProduct && blank($line['desc'] ?? null)) {
            return 'A free line needs a description: give desc, or product_id for a product of the catalogue.';
        }

        if ($hasProduct === isset($line['product_type'])) {
            return $hasProduct
                ? 'product_type is taken from the product: do not give it with product_id.'
                : 'A free line needs its type: give product_type (0 for a product, 1 for a service).';
        }

        return null;
    }

    /**
     * Error result naming the first of the lines given with a new document
     * that breaks the rule of document lines, null when none does.
     *
     * @param  list<array<string, mixed>>  $lines  Line arguments, as validated
     */
    protected function inlineLinesError(array $lines): ?Response
    {
        foreach ($lines as $index => $line) {
            if (($error = $this->lineRuleError($line)) !== null) {
                return Response::error("lines.{$index}: {$error}");
            }
        }

        return null;
    }

    /**
     * Error result when a line update gives product_type for a line of a
     * catalogue product, null otherwise.
     *
     * @param  array<string, mixed>  $line  Current line, as Dolibarr returns it
     * @param  array<string, mixed>  $changes
     */
    protected function productTypeChangeError(array $line, int $lineId, array $changes): ?Response
    {
        if (isset($changes['product_type']) && ! empty($line['fk_product'])) {
            return Response::error("The line {$lineId} is a catalogue product, whose type cannot be changed.");
        }

        return null;
    }

    /**
     * Type of a product of the catalogue: 0 for goods, 1 for a service.
     *
     * The line endpoints of proposals and supplier orders store the type
     * they are given, 0 by default, whatever the product.
     *
     * @throws ValidationException when the product does not exist or is hidden
     * @throws DolibarrApiException on a failure other than a refusal
     */
    protected function productType(McpContext $context, int $productId): int
    {
        try {
            $product = $context->client->get("products/{$productId}");
        } catch (DolibarrApiException $e) {
            if (! in_array($e->status, [401, 403, 404], true)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'product_id' => "Product {$productId} does not exist or is not visible to you.",
            ]);
        }

        return is_array($product) ? (int) ($product['type'] ?? 0) : 0;
    }

    /**
     * Fields of a document echoed back once it is deleted.
     *
     * @param  array<string, mixed>  $document  Document as Dolibarr returns it
     * @return array<string, mixed>
     */
    protected function deletedDocument(array $document): array
    {
        return array_intersect_key($document, array_flip([
            'id', 'ref', 'ref_client', 'ref_supplier', 'socid', 'status', 'total_ht', 'total_tva', 'total_ttc',
        ]));
    }

    /**
     * One line, reduced to the line fields of the entity.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>|null
     */
    protected function shapeLine(string $entity, array $line): ?array
    {
        $shaped = $this->shaper()->shape("{$entity}:full", ['lines' => [$line]], ['lines']);

        return is_array($shaped) ? ($shaped['lines'][0] ?? null) : null;
    }
}
