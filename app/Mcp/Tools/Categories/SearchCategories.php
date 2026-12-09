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
 * Finds categories whose label contains a text.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_categories')]
#[Description('Search categories (tags) whose label contains the given text, ignoring case and accents, optionally of one type. Use it to find a specific category, for example a product category before get_products_by_category. The text is matched literally: % and _ are ordinary characters, while an apostrophe, a double quote, a parenthesis or a control character matches any single character.')]
class SearchCategories extends DolibarrTool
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
     *
     * llx_categorie.label is 180 characters long.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(180)->description('Text to find in the category label')->required(),
            'type' => $this->typeParameter($schema),
            ...$this->listParameters($schema, 'category', 'categories'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->searchQuery($request, 'category', $this->containsCriterion('t.label', $request->string('query')->trim()->toString()));

        if ($request->filled('type')) {
            $query['type'] = $request->string('type')->toString();
        }

        return $this->categoryListResponse($request, 'category:standard', $context->client->list('categories', $query));
    }
}
