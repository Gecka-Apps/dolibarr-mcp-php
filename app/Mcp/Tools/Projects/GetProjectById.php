<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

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
 * Reads one project. Dolibarr refuses a private project to a caller who
 * is neither a contact of it nor allowed to read all projects; the tool
 * refuses the project of a third party the caller may not see.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_project_by_id')]
#[Description('Get the details of exactly one project by numeric ID. Use this only when you already know the internal Dolibarr project_id. Do not pass a project reference here.')]
class GetProjectById extends DolibarrTool
{
    use ChecksProjectThirdParty;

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
            'project_id' => $schema->integer()
                ->min(1)
                ->description('Exact numeric Dolibarr project ID.')
                ->required(),
            ...$this->detailParameters($schema, 'project'),
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $project = $context->client->get("projects/{$request->integer('project_id')}");

        if (($hidden = $this->hiddenProject($context, $request->integer('project_id'), is_array($project) ? $project : null)) !== null) {
            return $hidden;
        }

        $this->refuseUnknownFields($this->fields($request), [$project]);

        return $this->json($this->shaper()->shape('project:full', $project, $this->fields($request)));
    }
}
