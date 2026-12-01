<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Data;

/**
 * A Dolibarr user and the rights Dolibarr grants to that user.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final readonly class DolibarrIdentity
{
    /**
     * @param  list<string>  $rights  Dotted right paths, as Dolibarr nests them: "facture.lire", "societe.client.voir"
     */
    public function __construct(
        public int $id,
        public string $login,
        public ?string $name,
        public ?string $email,
        public bool $admin,
        public array $rights,
    ) {}

    /**
     * Whether Dolibarr grants the right at this dotted path.
     *
     * The admin flag does not imply business rights: Dolibarr only forces
     * user management rights on administrators.
     */
    public function hasRight(string $path): bool
    {
        return in_array($path, $this->rights, true);
    }

    /**
     * Whether Dolibarr grants every one of these rights.
     *
     * @param  list<string>  $paths
     */
    public function hasRights(array $paths): bool
    {
        return array_all($paths, fn(string $path): bool => $this->hasRight($path));
    }
}
