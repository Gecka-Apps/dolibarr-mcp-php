<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// Values a Dolibarr user card shows in place of a key it cannot decrypt,
// in the formats dolDecrypt() recognises.
dataset('encrypted api keys', [
    'dolcrypt' => 'dolcrypt:AES-256-CTR:a1b2c3d4e5f60718:U2FsdGVkX19rZXkK',
    'dolcrypt upper case' => 'DOLCRYPT:AES-256-CTR:a1b2c3d4e5f60718:U2FsdGVkX19rZXkK',
    'dolcrypt with a suffix' => 'dolcryptv2:AES-256-CTR:a1b2c3d4e5f60718:U2FsdGVkX19rZXkK',
    'dolobfuscation' => 'dolobfuscation:AES-256-CTR:a1b2c3d4e5f60718:U2FsdGVkX19rZXkK',
    'old method' => 'crypted:c2VjcmV0',
]);
