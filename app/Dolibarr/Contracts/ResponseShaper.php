<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Contracts;

/**
 * Reduces Dolibarr API responses to the fields worth sending to a model.
 *
 * Dolibarr objects carry hundreds of properties, most of them empty; the
 * shaper keeps a per-entity field set and drops the rest.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
interface ResponseShaper
{
    /**
     * Shape one object or a list of objects of the given entity.
     *
     * @param  string  $entity  Entity name: "invoice", "customer", "product"...
     * @param  list<string>|null  $fields  Fields to keep instead of the entity default
     */
    public function shape(string $entity, mixed $data, ?array $fields = null): mixed;

    /**
     * Value for the API "properties" query parameter of an entity, so
     * Dolibarr itself returns fewer fields. Null when the entity has no
     * field set.
     *
     * @param  list<string>|null  $fields
     */
    public function properties(string $entity, ?array $fields = null): ?string;
}
