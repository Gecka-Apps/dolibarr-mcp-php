<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the users and third-party contacts assigned to a project. The
 * endpoint appears in Dolibarr 23.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_project_contacts')]
#[Description('List the people assigned to a project with their role: Dolibarr users (source internal, id is the user ID) and contacts of third parties (source external, id is the contact ID). Each entry gives id, source, socid, firstname, lastname, email, code (role code, e.g. PROJECTLEADER), libelle (role label), status and statuscontact.')]
#[RequiresDolibarr(min: '23')]
class GetProjectContacts extends DolibarrTool
{
    use ChecksProjectThirdParty;
    use ReadsProjectContacts;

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
        return ['projet.lire'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->min(1)->description('Numeric Dolibarr project ID')->required(),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        if (($hidden = $this->hiddenProject($context, $request->integer('project_id'))) !== null) {
            return $hidden;
        }

        $contacts = $this->shapeContacts($this->projectContacts($context, $request->integer('project_id')));

        return $this->json(['count' => count($contacts), 'items' => $contacts]);
    }
}
