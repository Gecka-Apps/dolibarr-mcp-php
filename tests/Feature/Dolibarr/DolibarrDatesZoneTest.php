<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\DolibarrDates;
use App\Support\Settings;

it('takes the zone from the instance settings', function () {
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, 'Pacific/Noumea');

    expect(app(DolibarrDates::class)->timezone->getName())->toBe('Pacific/Noumea');
});

it('reads dates in UTC while no zone is chosen', function () {
    expect(app(Settings::class)->dolibarrTimezone())->toBeNull()
        ->and(app(DolibarrDates::class)->timezone->getName())->toBe('UTC');
});

it('applies a changed zone from the next request on', function () {
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, 'Pacific/Noumea');
    expect(app(DolibarrDates::class)->timezone->getName())->toBe('Pacific/Noumea');

    app()->forgetScopedInstances();
    app(Settings::class)->set(Settings::DOLIBARR_TIMEZONE, 'America/Martinique');

    expect(app(DolibarrDates::class)->timezone->getName())->toBe('America/Martinique');
});
