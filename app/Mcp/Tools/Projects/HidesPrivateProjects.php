<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;

/**
 * Keeps out of a project list the private projects the caller may not
 * see.
 *
 * Dolibarr up to 24.0.2 lists every project to anyone allowed to read
 * projects, while its interface shows a private project only to the
 * contacts of that project and to users allowed to read all projects. The
 * detail endpoint does apply that rule, so each private project of a page
 * is checked through it, unless the caller may read all projects.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait HidesPrivateProjects
{
    /**
     * Dolibarr right to read every project, private ones included.
     */
    private const string ALL_PROJECTS_RIGHT = 'projet.all.lire';

    /**
     * Add to a list query the properties the visibility check reads, when
     * the caller needs that check.
     *
     * @param  array<string, scalar|null>  $query
     * @param  list<string>  $needed  Other properties the tool reads
     * @return array<string, scalar|null>
     */
    protected function withVisibilityProperties(McpContext $context, array $query, array $needed = []): array
    {
        if (! isset($query['properties'])) {
            return $query;
        }

        if (! $context->identity->hasRight(self::ALL_PROJECTS_RIGHT)) {
            $needed = [...$needed, 'id', 'public'];
        }

        $properties = explode(',', (string) $query['properties']);
        $query['properties'] = implode(',', array_values(array_unique([...$properties, ...$needed])));

        return $query;
    }

    /**
     * The first projects of a list the caller may see, in their order.
     *
     * @param  array<mixed>  $projects
     * @param  int|null  $limit  Number of projects to keep, null for all
     * @return list<mixed>
     *
     * @throws DolibarrApiException
     */
    protected function visibleProjects(McpContext $context, array $projects, ?int $limit = null): array
    {
        $projects = array_values($projects);

        if ($context->identity->hasRight(self::ALL_PROJECTS_RIGHT)) {
            return array_slice($projects, 0, $limit);
        }

        $visible = [];

        foreach ($projects as $project) {
            if ($limit !== null && count($visible) >= $limit) {
                break;
            }

            if (is_array($project) && ((string) ($project['public'] ?? '') === '1' || $this->mayReadProject($context, $project['id'] ?? null))) {
                $visible[] = $project;
            }
        }

        return $visible;
    }

    /**
     * Whether Dolibarr lets the caller read one project.
     *
     * @throws DolibarrApiException on a failure other than a refusal
     */
    protected function mayReadProject(McpContext $context, mixed $id): bool
    {
        if (! is_numeric($id)) {
            return false;
        }

        try {
            $context->client->get('projects/' . (int) $id);
        } catch (DolibarrApiException $e) {
            if (in_array($e->status, [401, 403, 404], true)) {
                return false;
            }

            throw $e;
        }

        return true;
    }
}
