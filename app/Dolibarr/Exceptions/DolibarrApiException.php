<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Exceptions;

use RuntimeException;

/**
 * A Dolibarr API call failed. The status is the HTTP status Dolibarr
 * answered with, or 0 when no answer came back.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class DolibarrApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message, $status);
    }
}
