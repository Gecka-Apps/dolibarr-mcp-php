<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use RuntimeException;

/**
 * An update that cannot go on, with the reason for the administrator.
 *
 * The message is an untranslated string of lang/fr.json and its
 * placeholders are kept apart, so the reason can be shown later in the
 * language of whoever reads it.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UpdateFailedException extends RuntimeException
{
    /**
     * Create the exception.
     *
     * @param  array<string, string>  $replace  values of the placeholders of the message
     */
    public function __construct(string $message, public readonly array $replace = [])
    {
        parent::__construct($message);
    }

    /**
     * The reason in the current locale. A placeholder value that is itself
     * a known string, such as the reason a signature check gives, is
     * translated too.
     */
    public function translated(): string
    {
        $replace = array_map(fn(string $value): string => is_string($translated = __($value)) ? $translated : $value, $this->replace);

        return (string) __($this->getMessage(), $replace);
    }
}
