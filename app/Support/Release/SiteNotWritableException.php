<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Support\Release;

use RuntimeException;

/**
 * A file or folder of the site root that the web server cannot create.
 *
 * The message is meant for the person installing the server, who reads it
 * on a plain error page.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class SiteNotWritableException extends RuntimeException
{
    /**
     * Create the exception for a path relative to the site root. An empty
     * path designates the site root itself.
     */
    public function __construct(public readonly string $path)
    {
        $place = $path === ''
            ? 'the folder Dolibarr MCP was extracted to (the one that contains current.php)'
            : "\"{$path}\" in the folder Dolibarr MCP was extracted to";

        parent::__construct("The web server cannot write to {$place}. Give the web server write access to it, then reload this page.");
    }
}
