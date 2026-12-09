<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A customer invoice (llx_facture), as the invoices endpoints return it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Invoice extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'ref', 'socid', 'date', 'date_lim_reglement',
            'total_ht', 'total_tva', 'total_ttc', 'paye', 'status',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'ref', 'ref_ext', 'socid', 'date', 'date_lim_reglement',
            'total_ht', 'total_tva', 'total_ttc', 'paye', 'status',
            'fk_project', 'note_public', 'lines',
            'date_creation', 'date_modification',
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
            'type' => 't.type',
            'date' => 't.datef',
            'date_lim_reglement' => 't.date_lim_reglement',
            'date_creation' => 't.datec',
            'date_validation' => 't.date_valid',
            'date_modification' => 't.tms',
            'total_ht' => 't.total_ht',
            'total_tva' => 't.total_tva',
            'total_ttc' => 't.total_ttc',
            'paye' => 't.paye',
            'status' => 't.fk_statut',
            'fk_project' => 't.fk_projet',
        ];
    }

    /**
     * {@inheritDoc}
     *
     * llx_facture.date_valid is a date when installed and a date-time once
     * upgraded through 14.0, so it is read as a date-time.
     */
    public function dates(): array
    {
        return [
            'date' => DolibarrDates::DATE,
            'date_lim_reglement' => DolibarrDates::DATE,
            'date_pointoftax' => DolibarrDates::DATE,
            'retained_warranty_date_limit' => DolibarrDates::DATE,
            'date_validation' => DolibarrDates::DATETIME,
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
            'datem' => DolibarrDates::DATETIME,
            'date_closing' => DolibarrDates::DATETIME,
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
     *
     * The online payment URL carries the secure key that lets anyone pay
     * the invoice.
     */
    public function requestedOnly(): array
    {
        return ['online_payment_url'];
    }

    /**
     * {@inheritDoc}
     *
     * Dolibarr up to 24.0.4 ignores any other value and returns every
     * invoice.
     */
    public function statuses(): array
    {
        return ['draft', 'unpaid', 'paid', 'cancelled'];
    }
}
