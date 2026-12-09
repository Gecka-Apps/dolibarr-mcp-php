<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\Exceptions\DolibarrApiException;
use App\Mcp\McpContext;

/**
 * Contacts of a project, as GET projects/{id}/contacts lists them, reduced
 * to the identity of each contact and its role.
 *
 * For a user, the list carries the login and the personal address of the
 * user; for a third-party contact, its postal address. Neither is kept.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait ReadsProjectContacts
{
    /**
     * Fields kept on each contact.
     *
     * @var list<string>
     */
    private const array CONTACT_FIELDS = [
        'id', 'source', 'socid', 'firstname', 'lastname', 'email', 'code',
        'libelle', 'status', 'statuscontact',
    ];

    /**
     * Contacts of a project as Dolibarr lists them.
     *
     * @return list<array<mixed>>
     *
     * @throws DolibarrApiException
     */
    protected function projectContacts(McpContext $context, int $projectId): array
    {
        $contacts = $context->client->get("projects/{$projectId}/contacts");

        return is_array($contacts) ? array_values(array_filter($contacts, is_array(...))) : [];
    }

    /**
     * Contacts reduced to the kept fields.
     *
     * @param  list<array<mixed>>  $contacts
     * @return list<array<mixed>>
     */
    protected function shapeContacts(array $contacts): array
    {
        return array_map(fn(array $contact): array => array_intersect_key($contact, array_flip(self::CONTACT_FIELDS)), $contacts);
    }

    /**
     * Description of the source argument.
     */
    protected function sourceDescription(): string
    {
        return "internal: contact_id is a Dolibarr user ID; external: contact_id is the ID of a contact of a third party";
    }
}
