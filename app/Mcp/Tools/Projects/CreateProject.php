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
 * Creates a draft project.
 *
 * The status is not part of the payload: a project is validated through
 * its own workflow, not by writing its status. Dolibarr 20 to 24.0.4 does not
 * check that the creator may see the third party of the project, so for
 * a caller restricted to their own third parties the tool reads it first.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('create_project')]
#[Description('Create a new project, as a draft. Without ref, Dolibarr numbers it. A private project (the default) is visible only to its contacts and to the users allowed to read every project, and Dolibarr does not make its creator a contact. Returns the new project ID.')]
class CreateProject extends DolibarrTool
{
    use BuildsProjectPayload;

    /**
     * Arguments sent to Dolibarr under their own name.
     */
    private const array PASSTHROUGH = ['ref', 'title', 'description', 'socid'];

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
     *
     * Lengths are those of the llx_projet columns.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->max(255)->description('Project title')->required(),
            'ref' => $schema->string()->max(50)->description('Project reference. Default: the next number of the numbering module.'),
            'description' => $schema->string()->max(65535)->description('Project description'),
            'socid' => $schema->integer()->min(1)->description('Numeric ID of the third party the project is for'),
            'public' => $schema->boolean()->description('true: visible to every user allowed to read projects; false: private (Dolibarr default)'),
            'date_start' => $schema->string()->format('date')->description('Start date, YYYY-MM-DD'),
            'date_end' => $schema->string()->format('date')->description('End date, YYYY-MM-DD, not before the start date'),
        ];
    }

    /**
     * Create the project and return the identifier Dolibarr assigns.
     *
     * @throws ValidationException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $payload = $this->projectPayload($request, self::PASSTHROUGH);
        $payload['ref'] ??= 'auto';

        if ($request->has('public')) {
            $payload['public'] = $request->boolean('public') ? 1 : 0;
        }

        if ($request->filled('socid')) {
            $this->requireVisibleThirdParty($context, $request->integer('socid'));
        }

        return $this->json(['id' => $this->createdId($context->client->post('projects', $payload))]);
    }
}
