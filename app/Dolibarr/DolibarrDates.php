<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Dates of the Dolibarr REST API, which sends them as Unix timestamps.
 *
 * A date column (invoice date, due date) comes as midnight of that day in
 * the PHP time zone of the Dolibarr server: read in any other zone, the
 * timestamp can fall on the day before or after. A date-time column is a
 * true instant. Calendar dates are therefore written as YYYY-MM-DD in the
 * server zone, and date-times as ISO 8601 with the offset of that zone.
 *
 * The REST API discloses the zone to administrators of a non-production
 * instance only, so it comes from the instance settings, UTC while none
 * is chosen.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final readonly class DolibarrDates
{
    public const string DATE = 'date';

    public const string DATETIME = 'datetime';

    /**
     * Create the formatter for the time zone of the Dolibarr server.
     */
    public function __construct(public DateTimeZone $timezone) {}

    /**
     * Calendar date of a date column, as YYYY-MM-DD.
     */
    public function date(mixed $value): mixed
    {
        return $this->format($value, 'Y-m-d');
    }

    /**
     * Instant of a date-time column, as ISO 8601 with the offset of the
     * server zone.
     */
    public function dateTime(mixed $value): mixed
    {
        return $this->format($value, 'Y-m-d\TH:i:sP');
    }

    /**
     * Value of a column of the given kind, DATE or DATETIME.
     */
    public function as(string $kind, mixed $value): mixed
    {
        return $kind === self::DATE ? $this->date($value) : $this->dateTime($value);
    }

    /**
     * Current day in the server zone, at midnight.
     */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone)->startOfDay();
    }

    /**
     * Timestamp Dolibarr expects for a calendar date given as YYYY-MM-DD:
     * midnight of that day in the server zone, as it stores a date column.
     */
    public function timestamp(string $date): int
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone)->getTimestamp();
    }

    /**
     * A timestamp, as an integer or a string of digits, in the given
     * format. Dolibarr sends an empty date as null or an empty string,
     * both given back as null; any other value is returned unchanged.
     */
    private function format(mixed $value, string $format): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value)) {
            return $value;
        }

        return CarbonImmutable::createFromTimestamp($value, $this->timezone)->format($format);
    }
}
