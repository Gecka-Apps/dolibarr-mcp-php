<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Categories;

use App\Dolibarr\Entities\Category;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Category types written as their names, as the tools take them, rather
 * than the numeric codes Dolibarr returns.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait NamesCategoryTypes
{
    /**
     * Optional category type filter, restricted to the types of the
     * instance.
     */
    protected function typeParameter(JsonSchema $schema): Type
    {
        return $schema->string()
            ->enum(array_keys($this->categoryDefinition()->types()))
            ->description('Only categories of this type (actioncomm means agenda events). Default: every type.');
    }

    /**
     * Shaped page of categories, wrapped with its count and page as list
     * tools return them.
     *
     * @param  string  $entity  "category" or "category:<tier>"
     * @param  array<mixed>  $categories
     *
     * @throws ValidationException
     */
    protected function categoryListResponse(Request $request, string $entity, array $categories): Response
    {
        $categories = array_values($categories);
        $this->refuseUnknownFields($this->fields($request), $categories);

        return $this->json([
            'count' => count($categories),
            'page' => $request->integer('page', 1),
            'items' => $this->withTypeNames($this->shaper()->shape($entity, $categories, $this->fields($request))),
        ]);
    }

    /**
     * Shaped categories with the name of their type in "type". A code the
     * instance does not know is left as it is.
     *
     * @param  array<mixed>  $categories
     * @return array<mixed>
     */
    protected function withTypeNames(array $categories): array
    {
        $definition = $this->categoryDefinition();

        return array_map(function (mixed $category) use ($definition): mixed {
            if (is_array($category) && array_key_exists('type', $category)) {
                $category['type'] = $definition->typeName($category['type']) ?? $category['type'];
            }

            return $category;
        }, $categories);
    }

    /**
     * Definition of the category entity for the instance being served.
     */
    protected function categoryDefinition(): Category
    {
        $definition = $this->entity('category');
        assert($definition instanceof Category);

        return $definition;
    }
}
