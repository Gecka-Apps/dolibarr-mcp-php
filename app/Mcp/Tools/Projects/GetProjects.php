<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Entities\Project;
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
 * Pages through the projects, optionally of one status.
 *
 * The projects endpoint takes no status parameter, so the status filters
 * through sqlfilters, built from the enumeration only.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_projects')]
#[Description('Get a paginated list of projects from Dolibarr, optionally filtered by status (draft, open or closed; default: every status). Use this for overviews or to iterate through project pages, not to find a project by reference or title. Private projects you are not a contact of are left out, so a page can hold fewer projects than the limit while further pages still exist.')]
class GetProjects extends DolibarrTool
{
    use HidesPrivateProjects;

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
            ...$this->listParameters($schema, 'project', 'projects'),
            'status' => $schema->string()
                ->enum($this->entity('project')->statuses())
                ->description('Only projects of this status: draft, open (validated) or closed. Default: every status.'),
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $query = $this->withVisibilityProperties($context, $this->listQuery($request, 'project'));

        if ($request->filled('status')) {
            $query = $this->withCriteria($query, [$this->statusCriterion(Project::STATUS_CODES, $request->string('status')->toString())]);
        }

        $projects = $this->visibleProjects($context, $context->client->list('projects', $query));

        return $this->listResponse($request, 'project', $projects);
    }
}
