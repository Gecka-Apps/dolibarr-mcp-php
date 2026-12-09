<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Categories;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the categories of Dolibarr, of one type or all.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_categories')]
#[Description('Get a paginated list of categories (tags), optionally of one type: product, customer, supplier, contact, project... Use it to discover categories, for example a product category before get_products_by_category. Each category has its id, label, type and parent category id (fk_parent, 0 for a top-level category).')]
class GetCategories extends DolibarrTool
{
    use NamesCategoryTypes;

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
        return ['categorie.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $this->typeParameter($schema),
            ...$this->listParameters($schema, 'category', 'categories'),
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The type goes by name: Dolibarr reads the code 0 (product) as no
     * filter at all.
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'category');

        if ($request->filled('type')) {
            $query['type'] = $request->string('type')->toString();
        }

        return $this->categoryListResponse($request, 'category', $context->client->list('categories', $query));
    }
}
