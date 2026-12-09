<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Removes a role of a user or of a third-party contact from a project.
 *
 * DELETE projects/{id}/contact/{contactid}/{type} takes no source: Dolibarr
 * removes the first assignment with that ID and role, looking at users
 * before third-party contacts. A third-party contact sharing its ID and
 * role with an assigned user therefore cannot be removed through the API,
 * and the tool refuses rather than removing the user.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('remove_project_contact')]
#[Description('Remove a role of a Dolibarr user (source internal) or of a contact of a third party (source external) from a project. The other roles of that person stay. Returns the remaining contacts of the project.')]
#[RequiresDolibarr(min: '23')]
class RemoveProjectContact extends DolibarrTool
{
    use ChecksProjectThirdParty;
    use ReadsProjectContacts;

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
            'contact_id' => $schema->integer()->min(1)->description('Numeric ID of the user or of the third-party contact, per source')->required(),
            'type_contact' => $schema->string()->max(64)->pattern('^[A-Za-z0-9_]+$')->description('Role code to remove, as get_project_contacts gives it in code')->required(),
            'source' => $schema->string()->enum(['internal', 'external'])->description($this->sourceDescription())->required(),
        ];
    }

    /**
     * Find the assignment, make sure Dolibarr removes that one, remove it
     * and return the remaining contacts.
     *
     * @throws ValidationException
     * @throws DolibarrApiException
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $projectId = $request->integer('project_id');
        $contactId = $request->integer('contact_id');
        $role = $request->string('type_contact')->toString();
        $source = $request->string('source')->toString();

        if (($hidden = $this->hiddenProject($context, $projectId)) !== null) {
            return $hidden;
        }

        $contacts = $this->projectContacts($context, $projectId);
        $match = fn(string $from): bool => array_any(
            $contacts,
            fn(array $contact): bool => (string) ($contact['id'] ?? '') === (string) $contactId
                && ($contact['code'] ?? null) === $role
                && ($contact['source'] ?? null) === $from,
        );

        if (! $match($source)) {
            throw ValidationException::withMessages([
                'contact_id' => "The {$source} contact {$contactId} does not have the role {$role} on project {$projectId}.",
            ]);
        }

        if ($source === 'external' && $match('internal')) {
            throw ValidationException::withMessages([
                'contact_id' => "The user {$contactId} also has the role {$role} on project {$projectId}, and Dolibarr would remove that user instead of the third-party contact. Remove it in Dolibarr itself.",
            ]);
        }

        $context->client->delete("projects/{$projectId}/contact/{$contactId}/{$role}");

        $remaining = $this->shapeContacts($this->projectContacts($context, $projectId));

        return $this->json(['count' => count($remaining), 'items' => $remaining]);
    }
}
