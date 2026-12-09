<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses an API key in the encrypted form Dolibarr stores it in.
 *
 * When Dolibarr cannot decrypt a stored key, after its instance key has
 * changed, the user card shows the stored value instead of the key, and the
 * REST API refuses it with a 503. The prefixes are those dolDecrypt()
 * recognises.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class NotEncryptedApiKey implements ValidationRule
{
    /**
     * Whether the value is a Dolibarr encrypted value rather than a key.
     */
    public static function encrypted(string $value): bool
    {
        return (bool) preg_match('/^(?:(?:dolcrypt|dolobfuscation)[^:]*|crypted):/i', trim($value));
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && self::encrypted($value)) {
            $fail(__('This is the encrypted form in which Dolibarr stores the key, and Dolibarr could not decrypt it. On the Dolibarr user card, generate a new key and copy it before saving the card.'));
        }
    }
}
