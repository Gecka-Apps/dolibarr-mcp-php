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
 * Assigns a user or a third-party contact to a project, in a role of the
 * contact types dictionary.
 *
 * Dolibarr declares POST projects/{id}/contacts twice from 23; Restler
 * serves the second declaration, which checks access to the project.
 * Dolibarr ignores a role code it does not know and answers an error
 * without detail for a contact already assigned, so both are checked
 * first.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('add_project_contact')]
#[Description('Assign a Dolibarr user (source internal) or a contact of a third party (source external) to a project, in a role such as PROJECTLEADER or PROJECTCONTRIBUTOR. An unknown role is refused with the list of the roles Dolibarr accepts for that source. Returns the contacts of the project.')]
#[RequiresDolibarr(min: '23')]
class AddProjectContact extends DolibarrTool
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
            'type_contact' => $schema->string()->max(64)->pattern('^[A-Za-z0-9_]+$')->description('Role code, e.g. PROJECTLEADER or PROJECTCONTRIBUTOR')->required(),
            'source' => $schema->string()->enum(['internal', 'external'])->description($this->sourceDescription())->required(),
        ];
    }

    /**
     * Check the role and the existing assignments, assign, and return the
     * contacts of the project.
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

        $roles = $this->projectRoles($context, $source);

        if (($hidden = $this->hiddenProject($context, $projectId)) !== null) {
            return $hidden;
        }

        if (! in_array($role, $roles, true)) {
            throw ValidationException::withMessages([
                'type_contact' => "Unknown role {$role} for an {$source} contact of a project. Accepted: " . implode(', ', $roles) . '.',
            ]);
        }

        foreach ($this->projectContacts($context, $projectId) as $contact) {
            if ((string) ($contact['id'] ?? '') === (string) $contactId && ($contact['code'] ?? null) === $role && ($contact['source'] ?? null) === $source) {
                throw ValidationException::withMessages([
                    'contact_id' => "The {$source} contact {$contactId} already has the role {$role} on project {$projectId}.",
                ]);
            }
        }

        $context->client->post("projects/{$projectId}/contacts", [
            'fk_socpeople' => $contactId,
            'type_contact' => $role,
            'source' => $source,
        ]);

        $contacts = $this->projectContacts($context, $projectId);
        $added = array_find($contacts, fn(array $contact): bool => (string) ($contact['id'] ?? '') === (string) $contactId
            && ($contact['code'] ?? null) === $role
            && ($contact['source'] ?? null) === $source);

        if ($added !== null && ($added['statuscontact'] ?? null) === null) {
            return $this->undoDanglingLink($context, $contacts, $projectId, $contactId, $role, $source);
        }

        $contacts = $this->shapeContacts($contacts);

        return $this->json(['count' => count($contacts), 'items' => $contacts]);
    }

    /**
     * Remove an assignment to a user or contact that does not exist, which
     * Dolibarr 23 stores without checking, and report it.
     *
     * The removal takes the first assignment with that ID and role, users
     * first, so a third-party link with a user twin is left in place.
     *
     * @param  list<array<mixed>>  $contacts
     *
     * @throws DolibarrApiException
     */
    private function undoDanglingLink(McpContext $context, array $contacts, int $projectId, int $contactId, string $role, string $source): Response
    {
        $kind = $source === 'internal' ? 'user' : 'third-party contact';
        $twin = $source === 'external' && array_any($contacts, fn(array $contact): bool => (string) ($contact['id'] ?? '') === (string) $contactId
            && ($contact['code'] ?? null) === $role
            && ($contact['source'] ?? null) === 'internal');

        if ($twin) {
            return Response::error("There is no {$kind} {$contactId}, yet Dolibarr assigned it to project {$projectId}. Remove that assignment in Dolibarr itself.");
        }

        $context->client->delete("projects/{$projectId}/contact/{$contactId}/{$role}");

        return Response::error("There is no {$kind} {$contactId}: nothing was assigned to project {$projectId}.");
    }

    /**
     * Active role codes of a project contact of this source.
     *
     * The type filter of the dictionary is a LIKE, which also matches the
     * roles of project tasks.
     *
     * @return list<string>
     *
     * @throws DolibarrApiException
     */
    private function projectRoles(McpContext $context, string $source): array
    {
        $types = $context->client->list('setup/dictionary/contact_types', ['type' => 'project', 'active' => 1, 'limit' => 100]);

        return array_values(array_unique(array_map(
            fn(array $type): string => (string) $type['code'],
            array_filter($types, fn(mixed $type): bool => is_array($type) && ($type['type'] ?? null) === 'project' && ($type['source'] ?? null) === $source && isset($type['code'])),
        )));
    }
}
