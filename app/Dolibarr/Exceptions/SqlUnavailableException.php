<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Exceptions;

use RuntimeException;

/**
 * The Dolibarr database is not configured or cannot be reached.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SqlUnavailableException extends RuntimeException {}
