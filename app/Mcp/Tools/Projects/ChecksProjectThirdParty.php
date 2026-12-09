<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;
use Laravel\Mcp\Response;

/**
 * Keeps a caller restricted to their own third parties away from the
 * projects of the other third parties.
 *
 * The projects list applies that restriction, but from 20 to 24.0.4 the
 * endpoints of one project (detail, update, deletion, contacts) check only
 * the project rights and private project visibility, so they serve any
 * project to such a caller. For one,
 * the third party of the project is read first: Dolibarr answers it only
 * when the caller may see it. A project without third party stays
 * reachable.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait ChecksProjectThirdParty
{
    /**
     * Error result when the caller may not reach this project, null when
     * they may. Reads the project unless it is given.
     *
     * @param  array<mixed>|null  $project  The project as Dolibarr returned it
     *
     * @throws DolibarrApiException
     */
    protected function hiddenProject(McpContext $context, int $projectId, ?array $project = null): ?Response
    {
        if ($context->identity->hasRight(self::ALL_THIRD_PARTIES_RIGHT)) {
            return null;
        }

        $project ??= $context->client->get("projects/{$projectId}");
        $socid = is_array($project) && is_numeric($project['socid'] ?? null) ? (int) $project['socid'] : 0;

        if ($socid <= 0) {
            return null;
        }

        try {
            $context->client->get("thirdparties/{$socid}");
        } catch (DolibarrApiException $e) {
            if (in_array($e->status, [401, 403, 404], true)) {
                return Response::error("Project {$projectId} belongs to a third party you may not see.");
            }

            throw $e;
        }

        return null;
    }
}
