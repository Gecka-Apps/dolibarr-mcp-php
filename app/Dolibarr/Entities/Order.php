<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A customer order (llx_commande), as the orders endpoints return it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Order extends EntityDefinition
{
    /**
     * Status code (llx_commande.fk_statut) of each value of the status
     * filter.
     *
     * @var array<string, int>
     */
    public const array STATUS_CODES = [
        'draft' => 0,
        'validated' => 1,
        'in_process' => 2,
        'closed' => 3,
        'cancelled' => -1,
    ];

    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'ref', 'ref_client', 'socid', 'date', 'delivery_date', 'total_ht', 'total_ttc', 'status', 'billed',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'ref', 'ref_ext', 'ref_client', 'socid', 'date', 'delivery_date',
            'total_ht', 'total_tva', 'total_ttc', 'status', 'billed', 'fk_project',
            'lines', 'date_creation', 'date_modification',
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
            'date' => 't.date_commande',
            'delivery_date' => 't.date_livraison',
            'date_creation' => 't.date_creation',
            'date_validation' => 't.date_valid',
            'date_cloture' => 't.date_cloture',
            'date_modification' => 't.tms',
            'total_ht' => 't.total_ht',
            'total_tva' => 't.total_tva',
            'total_ttc' => 't.total_ttc',
            'status' => 't.fk_statut',
            'billed' => 't.facture',
            'fk_project' => 't.fk_projet',
        ];
    }

    /**
     * {@inheritDoc}
     *
     * llx_commande.date_commande is a date column; the delivery date is a
     * date-time.
     */
    public function dates(): array
    {
        return [
            'date' => DolibarrDates::DATE,
            'date_commande' => DolibarrDates::DATE,
            'date_lim_reglement' => DolibarrDates::DATE,
            'delivery_date' => DolibarrDates::DATETIME,
            'date_creation' => DolibarrDates::DATETIME,
            'date_validation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
            'date_cloture' => DolibarrDates::DATETIME,
            'tms' => DolibarrDates::DATETIME,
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
     * the order.
     */
    public function requestedOnly(): array
    {
        return ['online_payment_url'];
    }

    /**
     * {@inheritDoc}
     *
     * The orders endpoint has no status parameter: these values map to a
     * status code through STATUS_CODES.
     */
    public function statuses(): array
    {
        return array_keys(self::STATUS_CODES);
    }
}
