<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A project (llx_projet), as the projects endpoints return it.
 *
 * The API names the creation and modification dates date_c and date_m;
 * date_creation and date_modification stay empty.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Project extends EntityDefinition
{
    /**
     * Status code of each value of the status filter.
     *
     * @var array<string, int>
     */
    public const array STATUS_CODES = ['draft' => 0, 'open' => 1, 'closed' => 2];

    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'ref', 'title', 'socid', 'status', 'public', 'date_start',
            'date_end', 'budget_amount',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'ref', 'title', 'description', 'socid', 'status', 'public',
            'date_start', 'date_end', 'date_close', 'budget_amount',
            'usage_opportunity', 'opp_status', 'opp_amount', 'opp_percent',
            'note_public', 'date_c', 'date_m',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.rowid',
            'ref' => 't.ref',
            'title' => 't.title',
            'socid' => 't.fk_soc',
            'status' => 't.fk_statut',
            'public' => 't.public',
            'date_start' => 't.dateo',
            'date_end' => 't.datee',
            'date_close' => 't.date_close',
            'budget_amount' => 't.budget_amount',
            'opp_amount' => 't.opp_amount',
            'opp_percent' => 't.opp_percent',
            'date_c' => 't.datec',
            'date_m' => 't.tms',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'date_start' => DolibarrDates::DATE,
            'date_end' => DolibarrDates::DATE,
            'dateo' => DolibarrDates::DATE,
            'datee' => DolibarrDates::DATE,
            'date_close' => DolibarrDates::DATETIME,
            'date_c' => DolibarrDates::DATETIME,
            'date_m' => DolibarrDates::DATETIME,
            'date_start_event' => DolibarrDates::DATETIME,
            'date_end_event' => DolibarrDates::DATETIME,
            'date_creation' => DolibarrDates::DATETIME,
            'date_validation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
            'date_cloture' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The address a project was submitted from through a public page.
     */
    public function requestedOnly(): array
    {
        return ['ip'];
    }

    /**
     * {@inheritDoc}
     */
    public function statuses(): array
    {
        return array_keys(self::STATUS_CODES);
    }
}
