<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A supplier order (llx_commande_fournisseur), as the supplierorders
 * endpoints return it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SupplierOrder extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'ref', 'ref_supplier', 'socid', 'date_creation', 'date_commande',
            'delivery_date', 'total_ht', 'total_ttc', 'status', 'billed',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'ref', 'ref_supplier', 'socid', 'date_creation', 'date_valid',
            'date_approve', 'date_commande', 'delivery_date', 'total_ht', 'total_tva',
            'total_ttc', 'status', 'billed', 'fk_project', 'note_public', 'lines',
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
            'ref_supplier' => 't.ref_supplier',
            'socid' => 't.fk_soc',
            'date_creation' => 't.date_creation',
            'date_valid' => 't.date_valid',
            'date_approve' => 't.date_approve',
            'date_commande' => 't.date_commande',
            'delivery_date' => 't.date_livraison',
            'total_ht' => 't.total_ht',
            'total_tva' => 't.total_tva',
            'total_ttc' => 't.total_ttc',
            'status' => 't.fk_statut',
            'billed' => 't.billed',
            'fk_project' => 't.fk_projet',
        ];
    }

    /**
     * {@inheritDoc}
     *
     * "date" is the order date once the order is sent to the supplier,
     * the creation date before: it is written as the calendar day.
     */
    public function dates(): array
    {
        return [
            'date' => DolibarrDates::DATE,
            'date_commande' => DolibarrDates::DATE,
            'date_lim_reglement' => DolibarrDates::DATE,
            'delivery_date' => DolibarrDates::DATETIME,
            'date_creation' => DolibarrDates::DATETIME,
            'date_valid' => DolibarrDates::DATETIME,
            'date_approve' => DolibarrDates::DATETIME,
            'date_approve2' => DolibarrDates::DATETIME,
            'date_validation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
            'date_cloture' => DolibarrDates::DATETIME,
            'tms' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The lines also keep the reference of the product at the supplier.
     */
    public function lineFields(): array
    {
        return [...self::DOCUMENT_LINE_FIELDS, 'ref_supplier'];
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
     * Values of the status parameter of the supplierorders endpoint;
     * "cancelled" covers the orders cancelled before and after sending.
     */
    public function statuses(): array
    {
        return ['draft', 'validated', 'approved', 'running', 'received_start', 'received_end', 'cancelled', 'refused'];
    }
}
