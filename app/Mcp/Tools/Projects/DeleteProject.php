<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Exceptions\DolibarrApiException;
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
 * Deletes a project with its tasks and the time spent on them.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('delete_project')]
#[Description('Permanently delete a project, together with its tasks and the time spent recorded on them. This cannot be undone. Returns the ID, reference and title of the deleted project.')]
class DeleteProject extends DolibarrTool
{
    use ChecksProjectThirdParty;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Delete;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['projet.supprimer'];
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
     * Read the project, so what was deleted can be told back, then delete
     * it and check it is gone: Dolibarr answers "Project deleted" when the
     * deletion fails with an error code, which it takes for success.
     *
     * @throws DolibarrApiException
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $id = $request->integer('project_id');
        $project = $context->client->get("projects/{$id}");
        $project = is_array($project) ? $project : [];

        if (($hidden = $this->hiddenProject($context, $id, $project)) !== null) {
            return $hidden;
        }

        $this->deleteAndConfirm($context, "projects/{$id}", "project {$id}");

        return $this->json(['deleted' => array_intersect_key($project, array_flip(['id', 'ref', 'title']))]);
    }
}
