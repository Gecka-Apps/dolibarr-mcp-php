<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Exceptions;

use RuntimeException;

/**
 * A Dolibarr API call failed. The status is the HTTP status Dolibarr
 * answered with, or 0 when no answer came back.
 *
 * The reason is a short plain text fit to show the person who configured
 * the Dolibarr URL: what the server said, or why its answer cannot be used.
 * It is null when the status is all there is to tell.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class DolibarrApiException extends RuntimeException
{
    /**
     * Create the exception.
     *
     * @param  int  $status  HTTP status of the answer, 0 when there was none
     * @param  string|null  $reason  explanation given by the remote server, as plain text
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $reason = null,
    ) {
        parent::__construct($message, $status);
    }
}
