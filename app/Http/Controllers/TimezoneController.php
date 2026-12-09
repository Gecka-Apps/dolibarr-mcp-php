<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Controllers;

use DateTimeZone;
use Illuminate\Http\JsonResponse;

/**
 * Time zones the interface offers for the Dolibarr server.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class TimezoneController extends Controller
{
    /**
     * Every zone the "timezone" validation rule accepts, from the time zone
     * database of this PHP, which can differ from the one of the browser.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => DateTimeZone::listIdentifiers()]);
    }
}
