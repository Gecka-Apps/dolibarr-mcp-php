<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A recurring invoice template (llx_facture_rec).
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class InvoiceTemplate extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'title', 'socid', 'total_ht', 'total_ttc',
            'frequency', 'unit_frequency', 'date_when', 'date_last_gen',
            'nb_gen_done', 'nb_gen_max', 'suspended',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'title', 'socid', 'total_ht', 'total_tva', 'total_ttc',
            'frequency', 'unit_frequency', 'date_when', 'date_last_gen',
            'nb_gen_done', 'nb_gen_max', 'suspended', 'auto_validate',
            'fk_project', 'note_public', 'lines',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.rowid',
            'title' => 't.titre',
            'socid' => 't.fk_soc',
            'total_ht' => 't.total_ht',
            'total_tva' => 't.total_tva',
            'total_ttc' => 't.total_ttc',
            'frequency' => 't.frequency',
            'unit_frequency' => 't.unit_frequency',
            'date_when' => 't.date_when',
            'date_last_gen' => 't.date_last_gen',
            'nb_gen_done' => 't.nb_gen_done',
            'nb_gen_max' => 't.nb_gen_max',
            'suspended' => 't.suspended',
            'fk_project' => 't.fk_projet',
        ];
    }

    /**
     * {@inheritDoc}
     *
     * date_when, the next generation, and date_last_gen are date-time
     * columns of llx_facture_rec.
     */
    public function dates(): array
    {
        return [
            'date_when' => DolibarrDates::DATETIME,
            'date_last_gen' => DolibarrDates::DATETIME,
            'date_lim_reglement' => DolibarrDates::DATE,
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * A template line has no period of its own: date_start_fill and
     * date_end_fill tell whether each generated invoice line gets the
     * dates of the period it covers.
     */
    public function lineFields(): array
    {
        return [...self::DOCUMENT_LINE_FIELDS, 'date_start_fill', 'date_end_fill'];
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
     * A draft template has no frequency set, an active one generates
     * invoices, a suspended one has a frequency but generates nothing.
     */
    public function statuses(): array
    {
        return ['draft', 'active', 'suspended'];
    }
}
