<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Attributes;

use Attribute;

/**
 * Dolibarr versions a tool works with. The tool is neither listed nor
 * callable on an instance outside them.
 *
 * Bounds are inclusive and compare on the components they give:
 * #[RequiresDolibarr(min: '20.0', max: '23')] accepts 20.0.0 up to every
 * 23.x.y. An instance whose version cannot be read counts as the newest
 * Dolibarr, so it passes any minimum and no maximum.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class RequiresDolibarr
{
    /**
     * Declare the supported versions.
     */
    public function __construct(
        public ?string $min = null,
        public ?string $max = null,
    ) {}
}
