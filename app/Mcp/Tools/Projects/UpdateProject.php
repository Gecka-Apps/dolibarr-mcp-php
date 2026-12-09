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
 * Changes the descriptive fields of a project.
 *
 * Dolibarr writes whatever the payload names, so the payload is built
 * from a fixed list: the status stays out (validating, closing and
 * reopening have their own workflow), the opportunity status too (its
 * dictionary cannot be read through the API, so an ID cannot be checked),
 * and the third party, which Dolibarr 20 to 24.0.4 lets anyone move to a
 * third party they may not see.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('update_project')]
#[Description('Change the title, description, start and end dates, or opportunity amount and probability of an existing project. The status and the third party cannot be changed here. Returns the updated project.')]
class UpdateProject extends DolibarrTool
{
    use BuildsProjectPayload;
    use ChecksProjectThirdParty;

    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['title', 'description', 'opp_amount', 'opp_percent'];

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Write;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['projet.creer'];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project_id' => $schema->integer()->min(1)->description('Numeric Dolibarr project ID')->required(),
            'title' => $schema->string()->max(255)->description('Project title'),
            'description' => $schema->string()->max(65535)->description('Project description'),
            'date_start' => $schema->string()->format('date')->description('Start date, YYYY-MM-DD'),
            'date_end' => $schema->string()->format('date')->description('End date, YYYY-MM-DD, not before the start date'),
            'opp_amount' => $schema->number()->min(0)->description('Opportunity amount (lead value)'),
            'opp_percent' => $schema->number()->min(0)->max(100)->description('Opportunity win probability, in percent'),
        ];
    }

    /**
     * Send the changes and return the project Dolibarr answers with.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $this->projectPayload($request, self::PASSTHROUGH);

        if ($payload === []) {
            throw $this->nothingToChange('project_id');
        }

        if (($hidden = $this->hiddenProject($context, $request->integer('project_id'))) !== null) {
            return $hidden;
        }

        $project = $context->client->put("projects/{$request->integer('project_id')}", $payload);

        return $this->json($this->shaper()->shape('project:standard', $project));
    }
}
