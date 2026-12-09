<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use Carbon\CarbonImmutable;

// 30 November 2026 as a Dolibarr server in Pacific/Noumea sends it: midnight
// there, still 29 November in UTC.
const NOUMEA_INVOICE_DATE = 1795957200;

it('gives back the day of a date column in the zone of the Dolibarr server', function (string $zone, string $expected) {
    expect((new DolibarrDates(new DateTimeZone($zone)))->date(NOUMEA_INVOICE_DATE))->toBe($expected);
})->with([
    'server zone' => ['Pacific/Noumea', '2026-11-30'],
    'another zone' => ['UTC', '2026-11-29'],
]);

it('writes a date-time with the offset of the server zone', function () {
    $dates = new DolibarrDates(new DateTimeZone('Pacific/Noumea'));

    expect($dates->dateTime(1795990000))->toBe('2026-11-30T09:06:40+11:00')
        ->and(strtotime($dates->dateTime(1795990000)))->toBe(1795990000);
});

it('reads timestamps sent as strings and turns empty dates into null', function () {
    $dates = new DolibarrDates(new DateTimeZone('Pacific/Noumea'));

    expect($dates->date((string) NOUMEA_INVOICE_DATE))->toBe('2026-11-30')
        ->and($dates->date(''))->toBeNull()
        ->and($dates->dateTime(null))->toBeNull()
        ->and($dates->date('2026-11-30'))->toBe('2026-11-30')
        ->and($dates->as(DolibarrDates::DATE, NOUMEA_INVOICE_DATE))->toBe('2026-11-30')
        ->and($dates->as(DolibarrDates::DATETIME, NOUMEA_INVOICE_DATE))->toBe('2026-11-30T00:00:00+11:00');
});

it('sends a calendar date as midnight in the zone of the Dolibarr server', function (string $zone, int $expected) {
    expect((new DolibarrDates(new DateTimeZone($zone)))->timestamp('2026-11-30'))->toBe($expected);
})->with([
    'server zone' => ['Pacific/Noumea', NOUMEA_INVOICE_DATE],
    'UTC' => ['UTC', NOUMEA_INVOICE_DATE + 11 * 3600],
]);

it('takes today in the server zone', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 21:00:00', 'UTC'));

    try {
        expect((new DolibarrDates(new DateTimeZone('Pacific/Noumea')))->today()->toDateTimeString())->toBe('2026-12-01 00:00:00');
    } finally {
        CarbonImmutable::setTestNow();
    }
});
