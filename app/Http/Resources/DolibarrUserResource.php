<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A user record of the Dolibarr API, with whether a local record exists
 * for it.
 *
 * @property array<string, mixed>|object $resource Decoded Dolibarr user object
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class DolibarrUserResource extends JsonResource
{
    /**
     * Whether a local record exists for this Dolibarr user.
     */
    public bool $registered = false;

    /**
     * The fields of a Dolibarr user object the server relies on.
     *
     * Dolibarr serialises numbers and flags as strings, and carries the
     * status under "status" or under the older "statut".
     *
     * @param  array<string, mixed>|object  $raw
     * @return array{dolibarr_id: int, login: string, name: string|null, email: string|null, is_admin: bool, active: bool}
     */
    public static function fromDolibarr(array|object $raw): array
    {
        $raw = (array) $raw;
        $name = trim(self::text($raw['firstname'] ?? null) . ' ' . self::text($raw['lastname'] ?? null));
        $email = self::text($raw['email'] ?? null);

        return [
            'dolibarr_id' => (int) self::text($raw['id'] ?? null),
            'login' => self::text($raw['login'] ?? null),
            'name' => $name === '' ? null : $name,
            'email' => $email === '' ? null : $email,
            'is_admin' => (bool) (int) self::text($raw['admin'] ?? null),
            'active' => (int) self::text($raw['status'] ?? $raw['statut'] ?? null) === 1,
        ];
    }

    /**
     * Mark whether a local record exists for this Dolibarr user.
     */
    public function registered(bool $registered = true): static
    {
        $this->registered = $registered;

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...self::fromDolibarr($this->resource), 'registered' => $this->registered];
    }

    /**
     * A scalar field of the Dolibarr object as a string, empty when absent.
     */
    protected static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
