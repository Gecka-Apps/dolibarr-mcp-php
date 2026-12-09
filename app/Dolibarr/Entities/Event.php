<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * An agenda event (llx_actioncomm), as the agendaevents endpoints return
 * it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Event extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'datep', 'code', 'label', 'elementtype', 'elementid',
            'socid', 'fk_project', 'userownerid', 'percentage', 'email_to',
            'email_subject',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'datep', 'datef', 'code', 'type_code', 'label', 'location',
            'elementtype', 'elementid', 'socid', 'contact_id', 'fk_project',
            'userownerid', 'authorid', 'percentage', 'email_from', 'email_to',
            'email_tocc', 'email_subject', 'datec', 'datem',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.id',
            'datep' => 't.datep',
            'code' => 't.code',
            'label' => 't.label',
            'elementtype' => 't.elementtype',
            'elementid' => 't.fk_element',
            'socid' => 't.fk_soc',
            'fk_project' => 't.fk_project',
            'userownerid' => 't.fk_user_action',
            'percentage' => 't.percent',
            'datec' => 't.datec',
            'datem' => 't.tms',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'datep' => DolibarrDates::DATETIME,
            'datef' => DolibarrDates::DATETIME,
            'datec' => DolibarrDates::DATETIME,
            'datem' => DolibarrDates::DATETIME,
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
            'date_validation' => DolibarrDates::DATETIME,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * The private note of an email event holds the whole body of the
     * message, and the blind copies are hidden from the other recipients.
     */
    public function requestedOnly(): array
    {
        return ['note_private', 'email_tobcc'];
    }
}
