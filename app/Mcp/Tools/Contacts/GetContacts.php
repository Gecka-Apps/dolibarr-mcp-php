<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Contacts;

use App\Enums\ToolCategory;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Pages through the contacts of Dolibarr, optionally those of one third
 * party.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_contacts')]
#[Description('Get a paginated list of contacts (people and addresses of third parties) from Dolibarr, optionally only those of one third party. It does not search by name.')]
class GetContacts extends DolibarrTool
{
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
        return ['societe.contact.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->listParameters($schema, 'contact', 'contacts'),
            'socid' => $schema->integer()
                ->min(1)
                ->description('Only the contacts of this third party, by its numeric Dolibarr ID. Default: contacts of every third party.'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->listQuery($request, 'contact');

        if ($request->filled('socid')) {
            $query = $this->withCriteria($query, [$this->thirdPartyCriterion($request->integer('socid'))]);
        }

        return $this->listResponse($request, 'contact', $context->client->list('contacts', $query));
    }
}
