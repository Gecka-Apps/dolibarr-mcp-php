<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A Dolibarr user (llx_user), as the users endpoints return it.
 *
 * Answers are reduced to the identity of the user. A user record also
 * carries the addresses of the last logins, personal contact details,
 * salary fields, telephony credentials and the rights tree, so a field
 * outside available() is never returned, even when named.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class User extends EntityDefinition
{
    /**
     * Fields of the identity, returned by default.
     *
     * @var list<string>
     */
    public const array IDENTITY = ['id', 'login', 'firstname', 'lastname', 'email', 'status', 'admin'];

    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return self::IDENTITY;
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return self::IDENTITY;
    }

    /**
     * Fields a caller may name: the identity and the professional details.
     * email is the professional address.
     *
     * @return list<string>
     */
    public function available(): array
    {
        return [
            ...self::IDENTITY,
            'job', 'office_phone', 'office_fax', 'user_mobile', 'employee',
            'socid', 'fk_user', 'entity', 'lang', 'datec', 'datem',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.rowid',
            'login' => 't.login',
            'firstname' => 't.firstname',
            'lastname' => 't.lastname',
            'email' => 't.email',
            'status' => 't.statut',
            'admin' => 't.admin',
            'datec' => 't.datec',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'datec' => DolibarrDates::DATETIME,
            'datem' => DolibarrDates::DATETIME,
        ];
    }
}
