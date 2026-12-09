<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Products;

use App\Dolibarr\Entities\Product;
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
 * Creates a product or a service.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_product')]
#[Description('Create a new product or service and return its ID. The reference must be unused. Give the selling price either excluding tax (price) or including tax (price_ttc), not both. Dolibarr creates the product neither on sale nor on purchase unless status and status_buy say otherwise. Initial stock cannot be set here.')]
class CreateProduct extends DolibarrTool
{
    /**
     * Characters Dolibarr replaces with "_" in a new reference.
     */
    public const string REF_PATTERN = '^[^\s\'"\/\\\\:*?<>|\[\],;=°$]+$';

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
        return ['produit.creer'];
    }

    /**
     * {@inheritDoc}
     *
     * Lengths are those of the llx_product columns.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ref' => $schema->string()
                ->max(128)
                ->pattern(self::REF_PATTERN)
                ->description('Product reference (code), unique. No spaces, quotes or any of / \\ : * ? < > | [ ] , ; = ° $, which Dolibarr would replace.')
                ->required(),
            'label' => $schema->string()->max(255)->description('Product name')->required(),
            'type' => $schema->string()->enum(array_keys(Product::TYPES))->description('product for a physical good, service for a service')->required(),
            'description' => $schema->string()->description('Product description'),
            'price' => $schema->number()->min(0)->description('Selling price excluding tax'),
            'price_ttc' => $schema->number()->min(0)->description('Selling price including tax, instead of price'),
            'tva_tx' => $schema->number()->min(0)->max(100)->description('VAT rate in percent, e.g. 11 (Dolibarr default: 0)'),
            'status' => $schema->integer()->enum([0, 1])->description('1 = on sale, 0 = not on sale (Dolibarr default: 0)'),
            'status_buy' => $schema->integer()->enum([0, 1])->description('1 = on purchase, 0 = not on purchase (Dolibarr default: 0)'),
        ];
    }

    /**
     * Refuse a reference already in use, then create the product.
     *
     * The price base is always sent, since Dolibarr otherwise takes the
     * base configured for the instance and reads the other price as zero.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if ($request->filled('price') && $request->filled('price_ttc')) {
            throw ValidationException::withMessages(['price_ttc' => 'Give price or price_ttc, not both.']);
        }

        $ref = $request->string('ref')->trim()->toString();
        $existing = $this->productWithRef($context, $ref);

        if ($existing !== null) {
            return Response::error("A product with the reference '{$existing['ref']}' already exists (id {$existing['id']}).");
        }

        $payload = [
            'ref' => $ref,
            'label' => $request->string('label')->trim()->toString(),
            'type' => Product::TYPES[$request->string('type')->toString()],
            ...$request->only(['description', 'tva_tx', 'status', 'status_buy']),
        ];

        if ($request->filled('price_ttc')) {
            $payload += ['price_ttc' => $request->float('price_ttc'), 'price_base_type' => 'TTC'];
        } elseif ($request->filled('price')) {
            $payload += ['price' => $request->float('price'), 'price_base_type' => 'HT'];
        }

        $id = $context->client->post('products', $payload);

        return $this->json(['id' => $this->createdId($id)]);
    }

    /**
     * Product of the given reference, case aside, or null.
     *
     * @return array<string, mixed>|null
     */
    private function productWithRef(McpContext $context, string $ref): ?array
    {
        $candidates = $context->client->list('products', [
            'limit' => 25,
            'properties' => 'id,ref',
            'sqlfilters' => $this->equalsCriterion('t.ref', $ref),
        ]);

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && mb_strtolower((string) ($candidate['ref'] ?? '')) === mb_strtolower($ref)) {
                return $candidate;
            }
        }

        return null;
    }
}
