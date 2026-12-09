<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

/**
 * Root of a site installed from a release zip.
 *
 * The front controller shipped in the zip defines the root constant before
 * handing over to the current release. A plain checkout never defines it,
 * which keeps the Laravel defaults in development and in the test suite.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final class Site
{
    /**
     * Constant holding the absolute path of the site root.
     */
    public const ROOT_CONSTANT = 'DOLIBARR_MCP_ROOT';

    /**
     * Absolute path of the site root, or null outside a deployed site.
     */
    public static function root(): ?string
    {
        if (! defined(self::ROOT_CONSTANT)) {
            return null;
        }

        $root = constant(self::ROOT_CONSTANT);

        return is_string($root) ? $root : null;
    }

    /**
     * Whether the code runs from a deployed release.
     */
    public static function deployed(): bool
    {
        return self::root() !== null;
    }
}
