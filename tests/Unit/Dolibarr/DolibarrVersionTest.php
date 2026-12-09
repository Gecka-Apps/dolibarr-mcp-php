<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Data\DolibarrVersion;

it('reads the versions Dolibarr reports and nothing else', function (mixed $value, ?string $expected) {
    $version = DolibarrVersion::parse($value);

    expect($version->value)->toBe($expected)
        ->and($version->known())->toBe($expected !== null);
})->with([
    'release' => ['23.0.3', '23.0.3'],
    'pre-release' => ['24.0.0-beta', '24.0.0-beta'],
    'padded' => [' 22.0.1 ', '22.0.1'],
    'empty' => ['', null],
    'text' => ['unknown', null],
    'number' => [23, null],
    'null' => [null, null],
]);

it('compares on the components a bound gives', function (string $version, string $bound, bool $atLeast, bool $atMost) {
    $version = new DolibarrVersion($version);

    expect($version->atLeast($bound))->toBe($atLeast)
        ->and($version->atMost($bound))->toBe($atMost);
})->with([
    'same major' => ['23.0.3', '23', true, true],
    'same minor' => ['23.0.3', '23.0', true, true],
    'older patch' => ['23.0.3', '23.0.4', false, true],
    'newer major' => ['23.0.3', '22', true, false],
    'older major' => ['19.0.2', '20.0', false, true],
    'pre-release counts as its release' => ['24.0.0-beta', '24.0.0', true, true],
    'double-digit components' => ['20.10.0', '20.9', true, false],
]);

it('takes an unknown version for the newest Dolibarr', function () {
    $version = new DolibarrVersion();

    expect($version->known())->toBeFalse()
        ->and($version->atLeast('99'))->toBeTrue()
        ->and($version->atMost('99'))->toBeFalse()
        ->and($version->within('20', null))->toBeTrue()
        ->and($version->within(null, '23'))->toBeFalse()
        ->and($version->pick(['14' => 'old', '22.0' => 'new']))->toBe('new')
        ->and((string) $version)->toBe('unknown');
});

it('checks both bounds, a missing one leaving that side open', function (?string $min, ?string $max, bool $expected) {
    expect((new DolibarrVersion('21.0.2'))->within($min, $max))->toBe($expected);
})->with([
    'no bound' => [null, null, true],
    'inside' => ['20.0', '23', true],
    'on the minimum' => ['21.0.2', null, true],
    'on the maximum major' => [null, '21', true],
    'below the minimum' => ['22', null, false],
    'above the maximum' => [null, '20', false],
]);

it('picks the newest variant the instance runs', function (string $version, string $expected) {
    $variants = ['22.0' => 'status', '14' => 'fk_statut', '20.0.1' => 'fk_statut_patched'];

    expect((new DolibarrVersion($version))->pick($variants))->toBe($expected);
})->with([
    'older than every variant' => ['12.0.5', 'fk_statut'],
    'first variant' => ['18.0.0', 'fk_statut'],
    'patch release' => ['20.0.1', 'fk_statut_patched'],
    'between' => ['21.0.0', 'fk_statut_patched'],
    'newest' => ['24.0.0', 'status'],
]);
