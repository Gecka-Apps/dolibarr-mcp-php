<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Rules\NotEncryptedApiKey;

it('recognises the encrypted form of a key, surrounding spaces included', function (string $value) {
    expect(NotEncryptedApiKey::encrypted($value))->toBeTrue()
        ->and(NotEncryptedApiKey::encrypted(" {$value} "))->toBeTrue();
})->with('encrypted api keys');

it('lets keys through', function (string $value) {
    expect(NotEncryptedApiKey::encrypted($value))->toBeFalse();
})->with([
    'generated key' => 'f3a9c1d2e4b5a6978877665544332211',
    'prefix later in the value' => 'abcdolcrypt:AES-256-CTR:x',
    'prefix without a colon' => 'dolcryptAES256',
]);
