<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A contact or address of a third party (llx_socpeople), as the contacts
 * endpoints return it.
 *
 * The status is read from "statut": "status" is null in the lists of
 * Dolibarr 22.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Contact extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'firstname', 'lastname', 'email', 'phone_pro',
            'phone_mobile', 'poste', 'socid', 'statut',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'civility_code', 'firstname', 'lastname', 'email',
            'phone_pro', 'phone_mobile', 'poste', 'socid', 'socname',
            'address', 'zip', 'town', 'country_id', 'country_code', 'statut',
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
            'lastname' => 't.lastname',
            'firstname' => 't.firstname',
            'email' => 't.email',
            'phone_pro' => 't.phone',
            'phone_mobile' => 't.phone_mobile',
            'poste' => 't.poste',
            'socid' => 't.fk_soc',
            'zip' => 't.zip',
            'town' => 't.town',
            'country_id' => 't.fk_pays',
            'statut' => 't.statut',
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
            'birthday' => DolibarrDates::DATE,
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The birthday and the personal phone number belong to the private
     * life of the person.
     */
    public function requestedOnly(): array
    {
        return ['birthday', 'phone_perso'];
    }
}
