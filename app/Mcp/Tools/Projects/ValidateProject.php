<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Entities\Project;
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
 * Validates a draft project through the validation endpoint of Dolibarr.
 *
 * Dolibarr validates a project of a third party the caller may not see,
 * and answers with a message only, so the project is read before and
 * after.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('validate_project')]
#[Description('Validate a draft project: Dolibarr opens it, so time can be recorded and documents linked to it. Only a draft project can be validated. Returns the validated project.')]
class ValidateProject extends DolibarrTool
{
    use ChecksProjectThirdParty;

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
     * The project is read first, which takes the read right.
     */
    public function requiredRights(): array
    {
        return ['projet.lire', 'projet.creer'];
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
     * Read the project, check the caller may reach it and it is a draft,
     * validate it and return it as it is afterwards.
     *
     * The endpoint refuses a request without a body, hence notrigger.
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

        $status = (string) ($project['status'] ?? $project['statut'] ?? '');

        if ($status !== (string) Project::STATUS_CODES['draft']) {
            throw ValidationException::withMessages([
                'status' => sprintf(
                    'Project %s is not a draft (status %s): only a draft can be validated.',
                    $project['ref'] ?? $id,
                    $status === '' ? 'unknown' : $status,
                ),
            ]);
        }

        $context->client->post("projects/{$id}/validate", ['notrigger' => 0]);

        return $this->json($this->shaper()->shape('project:standard', $context->client->get("projects/{$id}")));
    }
}
