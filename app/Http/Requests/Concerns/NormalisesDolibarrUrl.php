<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests\Concerns;

use App\Dolibarr\Exceptions\DolibarrApiException;
use Illuminate\Support\Str;

/**
 * Reads the "dolibarr_url" field of a request as the base URL of the
 * Dolibarr REST API.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait NormalisesDolibarrUrl
{
    /**
     * The submitted URL, ending in /api/index.php without a trailing slash.
     *
     * Both the Dolibarr root ("https://erp.example.com/") and the API
     * entry point ("https://erp.example.com/api/index.php/") are accepted.
     */
    public function dolibarrUrl(): string
    {
        $url = rtrim(Str::before(Str::before($this->string('dolibarr_url')->trim()->toString(), '#'), '?'), '/');

        return match (true) {
            (bool) preg_match('#/api/index\.php$#i', $url) => $url,
            (bool) preg_match('#/api$#i', $url) => $url . '/index.php',
            default => $url . '/api/index.php',
        };
    }

    /**
     * Validation message for a URL that does not lead to a working
     * Dolibarr API, with the reason the client gave when it has one.
     */
    protected function unreachableMessage(DolibarrApiException $exception): string
    {
        return match (true) {
            $exception->reason === null && $exception->status === 0 => __('Dolibarr cannot be reached at this URL.'),
            $exception->reason === null => __('Dolibarr answers with HTTP :status at this URL.', ['status' => $exception->status]),
            $exception->status === 0 => __('Dolibarr cannot be reached at this URL: :reason', ['reason' => $exception->reason]),
            default => __('Dolibarr answers with HTTP :status at this URL: :reason', ['status' => $exception->status, 'reason' => $exception->reason]),
        };
    }
}
