<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A commercial proposal (llx_propal), as the proposals endpoints return it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Proposal extends EntityDefinition
{
    /**
     * Status code of each value of the status filter, as stored in
     * llx_propal.fk_statut.
     *
     * @var array<string, int>
     */
    public const array STATUS_CODES = [
        'draft' => 0,
        'validated' => 1,
        'signed' => 2,
        'not_signed' => 3,
        'billed' => 4,
    ];

    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'ref', 'socid', 'date', 'fin_validite', 'total_ht', 'total_ttc', 'status',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'ref', 'ref_ext', 'ref_client', 'socid', 'date', 'fin_validite',
            'total_ht', 'total_tva', 'total_ttc', 'status', 'fk_project',
            'note_public', 'lines', 'date_creation', 'date_validation',
            'date_signature', 'date_modification',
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
            'ref_ext' => 't.ref_ext',
            'ref_client' => 't.ref_client',
            'socid' => 't.fk_soc',
            'date' => 't.datep',
            'fin_validite' => 't.fin_validite',
            'date_creation' => 't.datec',
            'date_validation' => 't.date_valid',
            'date_signature' => 't.date_signature',
            'date_modification' => 't.tms',
            'total_ht' => 't.total_ht',
            'total_tva' => 't.total_tva',
            'total_ttc' => 't.total_ttc',
            'status' => 't.fk_statut',
            'fk_project' => 't.fk_projet',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'date' => DolibarrDates::DATE,
            'datep' => DolibarrDates::DATE,
            'delivery_date' => DolibarrDates::DATE,
            'fin_validite' => DolibarrDates::DATETIME,
            'date_creation' => DolibarrDates::DATETIME,
            'datec' => DolibarrDates::DATETIME,
            'date_validation' => DolibarrDates::DATETIME,
            'datev' => DolibarrDates::DATETIME,
            'date_signature' => DolibarrDates::DATETIME,
            'date_cloture' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function lineFields(): array
    {
        return self::DOCUMENT_LINE_FIELDS;
    }

    /**
     * {@inheritDoc}
     */
    public function lineDates(): array
    {
        return self::DOCUMENT_LINE_DATES;
    }

    /**
     * {@inheritDoc}
     */
    public function statuses(): array
    {
        return array_keys(self::STATUS_CODES);
    }
}
