<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Categories;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Checks shared by the tools that link an object to a category and unlink
 * it, on categories/{id}/objects/{type}/{object_id}.
 *
 * Dolibarr checks the category read right and the write right of the
 * module of the object, never the category write right. It checks neither
 * that the category is of the type of the object up to 24.0.2 nor, up to
 * 24.0.1, that a user restricted to their own third parties may see the
 * object: the tools do both.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait LinksObjects
{
    use NamesCategoryTypes;

    /**
     * Rights that allow linking each object type, as alternatives each
     * made of rights all required.
     *
     * Dolibarr lets agenda events be linked with the read right on every
     * event; the tools also require the right to create events.
     *
     * @var array<string, list<list<string>>>
     */
    private const array OBJECT_RIGHTS = [
        'product' => [['produit.creer'], ['service.creer']],
        'customer' => [['societe.creer']],
        'supplier' => [['societe.creer']],
        'contact' => [['societe.contact.creer']],
        'member' => [['adherent.creer']],
        'project' => [['projet.creer']],
        'actioncomm' => [['agenda.allactions.read', 'agenda.allactions.create']],
    ];

    /**
     * Endpoint reading each object type that Dolibarr narrows to the third
     * parties of a restricted user.
     *
     * @var array<string, string>
     */
    private const array RESTRICTED_LOOKUPS = [
        'customer' => 'thirdparties',
        'supplier' => 'thirdparties',
        'contact' => 'contacts',
        'project' => 'projects',
    ];

    /**
     * The category, object type and object arguments.
     *
     * @return array<string, Type>
     */
    protected function linkParameters(JsonSchema $schema): array
    {
        return [
            'category_id' => $schema->integer()->min(1)->description('Category ID')->required(),
            'object_type' => $schema->string()
                ->enum(array_keys(self::OBJECT_RIGHTS))
                ->description('Type of the object, which must also be the type of the category (customer and supplier are distinct; actioncomm is an agenda event)')
                ->required(),
            'object_id' => $schema->integer()->min(1)->description('ID of the object')->required(),
        ];
    }

    /**
     * Error for a link the user may not change or that makes no sense, or
     * null when the call can go to Dolibarr.
     *
     * @throws DolibarrApiException when Dolibarr refuses to show the category
     */
    protected function refuseLink(Request $request, McpContext $context): ?Response
    {
        $type = $request->string('object_type')->toString();
        $objectId = $request->integer('object_id');
        $categoryId = $request->integer('category_id');

        $allowed = array_any(self::OBJECT_RIGHTS[$type], fn(array $rights): bool => $context->identity->hasRights($rights));

        if (! $allowed) {
            return Response::error(sprintf(
                'Changing the categories of a %s takes the Dolibarr right %s, which the user lacks.',
                $type,
                implode(' or ', array_map(fn(array $rights): string => implode(' and ', $rights), self::OBJECT_RIGHTS[$type])),
            ));
        }

        $category = $context->client->get("categories/{$categoryId}");
        $categoryType = is_array($category) ? $this->categoryDefinition()->typeName($category['type'] ?? null) : null;

        if ($categoryType !== $type) {
            return Response::error(sprintf('Category %d is a %s category, not a %s category.', $categoryId, $categoryType ?? 'unknown', $type));
        }

        if (isset(self::RESTRICTED_LOOKUPS[$type]) && ! $context->identity->hasRight(self::ALL_THIRD_PARTIES_RIGHT)) {
            try {
                $context->client->get(self::RESTRICTED_LOOKUPS[$type] . "/{$objectId}");
            } catch (DolibarrApiException $e) {
                if ($e->status === 0 || $e->status >= 500) {
                    throw $e;
                }

                return Response::error("The user cannot see {$type} {$objectId} (HTTP {$e->status}).");
            }
        }

        return null;
    }

    /**
     * Send the link or unlink call, reporting a missing object as such:
     * Dolibarr answers it with an internal error.
     *
     * @throws DolibarrApiException
     */
    protected function sendLink(Request $request, McpContext $context, string $method): ?Response
    {
        $type = $request->string('object_type')->toString();
        $objectId = $request->integer('object_id');
        $path = "categories/{$request->integer('category_id')}/objects/{$type}/{$objectId}";

        try {
            $method === 'POST' ? $context->client->post($path) : $context->client->delete($path);
        } catch (DolibarrApiException $e) {
            if ($e->status === 500 && str_contains($e->getMessage(), 'Error when fetching object')) {
                return Response::error("No {$type} has the id {$objectId}.");
            }

            throw $e;
        }

        return null;
    }
}
