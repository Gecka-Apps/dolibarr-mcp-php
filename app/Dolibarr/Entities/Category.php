<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A category, or tag, of any type (llx_categorie).
 *
 * Dolibarr stores the type as a number and returns it as a numeric
 * string; the categories endpoints filter on its name.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Category extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'label', 'type', 'fk_parent',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'label', 'description', 'type', 'fk_parent', 'color',
            'position', 'visible', 'date_creation', 'date_modification',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.rowid',
            'label' => 't.label',
            'type' => 't.type',
            'fk_parent' => 't.fk_parent',
            'position' => 't.position',
            'date_creation' => 't.date_creation',
            'date_modification' => 't.tms',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * Code of each category type the instance knows, by name, as in
     * Categorie::$MAP_ID without its "service" alias of "product".
     *
     * @return array<string, int>
     */
    public function types(): array
    {
        $types = [
            'product' => 0,
            'supplier' => 1,
            'customer' => 2,
            'member' => 3,
            'contact' => 4,
            'bank_account' => 5,
            'project' => 6,
            'user' => 7,
            'bank_line' => 8,
            'warehouse' => 9,
            'actioncomm' => 10,
            'website_page' => 11,
            'ticket' => 12,
            'knowledgemanagement' => 13,
            'fichinter' => 14,
            'order' => 16,
            'invoice' => 17,
            'supplier_order' => 20,
            'supplier_invoice' => 21,
        ];

        return $types + $this->version->pick([
            '14' => [],
            '23' => ['supplier_proposal' => 22, 'propal' => 23, 'project_task' => 24],
            '24' => ['supplier_proposal' => 22, 'propal' => 23, 'project_task' => 24, 'mo' => 25],
        ]);
    }

    /**
     * Name of a category type code, or null for a code the instance does
     * not know.
     */
    public function typeName(mixed $code): ?string
    {
        if (! is_int($code) && ! (is_string($code) && ctype_digit($code))) {
            return null;
        }

        $name = array_search((int) $code, $this->types(), true);

        return $name === false ? null : $name;
    }
}
