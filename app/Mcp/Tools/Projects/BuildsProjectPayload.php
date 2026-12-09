<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Projects;

use App\Dolibarr\DolibarrDates;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * Payload of the project write tools: the arguments sent under their own
 * name, and the start and end dates as Dolibarr stores a calendar date.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait BuildsProjectPayload
{
    /**
     * Payload of the given arguments, dates converted.
     *
     * @param  list<string>  $passthrough  Arguments sent under their own name
     * @return array<string, mixed>
     *
     * @throws ValidationException when the end date comes before the start date
     */
    protected function projectPayload(Request $request, array $passthrough): array
    {
        $payload = $request->all($passthrough);
        $dates = app(DolibarrDates::class);

        foreach (['date_start', 'date_end'] as $field) {
            if ($request->filled($field)) {
                $payload[$field] = $dates->timestamp($request->string($field)->toString());
            }
        }

        if (isset($payload['date_start'], $payload['date_end']) && $payload['date_end'] < $payload['date_start']) {
            throw ValidationException::withMessages([
                'date_end' => 'The end date comes before the start date.',
            ]);
        }

        return $payload;
    }
}
