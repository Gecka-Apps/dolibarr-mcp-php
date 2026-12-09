<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Support\Facades\Validator;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

it('lists the time zones to anyone, before and after installation', function (bool $installed) {
    if ($installed) {
        $this->installServer();
    }

    $zones = $this->getJson('/api/timezones')->assertOk()->json('data');

    expect($zones)->toContain('Pacific/Noumea', 'UTC', 'America/Martinique')
        ->and($zones)->toBe(DateTimeZone::listIdentifiers());
})->with(['not installed' => false, 'installed' => true]);

it('lists exactly the zones the validation rule accepts', function () {
    $zones = $this->getJson('/api/timezones')->json('data');

    foreach ($zones as $zone) {
        expect(Validator::make(['timezone' => $zone], ['timezone' => 'timezone'])->passes())->toBeTrue("{$zone} is refused.");
    }
});
