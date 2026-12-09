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
 * Links an object to a category.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('link_category')]
#[Description('Tag an object with an existing category: a product or service, a customer, a supplier, a contact, a member, a project or an agenda event (actioncomm). The category must be of the same type as the object. Linking an object already in the category succeeds without change. Takes the Dolibarr right to modify that kind of object.')]
class LinkCategory extends DolibarrTool
{
    use LinksObjects;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     *
     * The write right of the module of the object is checked when the
     * object type is known, at call time.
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
        return $this->linkParameters($schema);
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $refused = $this->refuseLink($request, $context) ?? $this->sendLink($request, $context, 'POST');

        return $refused ?? $this->json([
            'linked' => true,
            'category_id' => $request->integer('category_id'),
            'object_type' => $request->string('object_type')->toString(),
            'object_id' => $request->integer('object_id'),
        ]);
    }
}
