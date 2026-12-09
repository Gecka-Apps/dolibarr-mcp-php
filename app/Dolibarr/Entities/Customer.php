<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A third party (llx_societe), customer, supplier or both, as the
 * thirdparties endpoints return it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Customer extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'name', 'name_alias', 'email', 'phone', 'status', 'client',
            'fournisseur', 'town', 'zip', 'country_code', 'code_client',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'name', 'name_alias', 'email', 'phone', 'address', 'town',
            'zip', 'country_id', 'country_code', 'idprof1', 'tva_intra',
            'status', 'client', 'fournisseur', 'code_client',
            'code_fournisseur', 'date_creation', 'date_modification',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.rowid',
            'name' => 't.nom',
            'name_alias' => 't.name_alias',
            'code_client' => 't.code_client',
            'code_fournisseur' => 't.code_fournisseur',
            'email' => 't.email',
            'phone' => 't.phone',
            'address' => 't.address',
            'zip' => 't.zip',
            'town' => 't.town',
            'country_id' => 't.fk_pays',
            'idprof1' => 't.siren',
            'tva_intra' => 't.tva_intra',
            'client' => 't.client',
            'fournisseur' => 't.fournisseur',
            'status' => 't.status',
            'date_creation' => 't.datec',
            'date_modification' => 't.tms',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'birth' => DolibarrDates::DATE,
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The web service key is a credential for the web service of the
     * third party.
     */
    public function requestedOnly(): array
    {
        return ['webservices_key'];
    }
}
