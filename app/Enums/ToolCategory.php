<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Enums;

/**
 * Access class of an MCP tool, matched against the permissions an
 * administrator grants to each user.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
enum ToolCategory: string
{
    /** Reads through the Dolibarr REST API. */
    case Read = 'read';

    /** Creates or updates through the Dolibarr REST API. */
    case Write = 'write';

    /** Deletes through the Dolibarr REST API, which cannot be undone. */
    case Delete = 'delete';

    /** Reads the Dolibarr database directly (sales analytics, stock). */
    case Sql = 'sql';

    /** Reads the general ledger from the Dolibarr database. */
    case Accounting = 'accounting';
}
