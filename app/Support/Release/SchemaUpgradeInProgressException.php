<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use RuntimeException;

/**
 * Another request is still migrating the database.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SchemaUpgradeInProgressException extends RuntimeException
{
    /**
     * Create the exception.
     */
    public function __construct()
    {
        parent::__construct('The database is being migrated by another request.');
    }
}
