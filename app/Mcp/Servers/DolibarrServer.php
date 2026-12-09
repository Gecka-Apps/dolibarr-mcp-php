<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Servers;

use App\Mcp\Tools\DolibarrTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use ReflectionClass;

/**
 * MCP server exposing a Dolibarr instance to the authenticated user.
 *
 * Every tool runs with the user's own API key, and the list adapts to the
 * permissions the administrator granted, the rights Dolibarr grants and
 * the version of the instance.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('Dolibarr')]
#[Version('0.1.3')]
#[Instructions('Access to the Dolibarr ERP of the connected user. Every call runs with that user\'s Dolibarr rights, so only the tools the user may use are listed. Identifiers are internal Dolibarr numeric IDs; list tools paginate from page 1. Calendar dates are YYYY-MM-DD as Dolibarr shows them, date-times are ISO 8601 with the offset of the Dolibarr server.')]
class DolibarrServer extends Server
{
    /**
     * Tool classes found in the process, kept for the requests that follow
     * in a long-running worker.
     *
     * @var list<class-string<DolibarrTool>>|null
     */
    private static ?array $toolClasses = null;

    /**
     * Concrete tools of the domain folders under app/Mcp/Tools, ordered by
     * path. Each one is filtered per request.
     *
     * One glob over the domain folders finds the files, and the class name
     * follows from the path by PSR-4, so no file is read or parsed beyond
     * the autoloading every listed tool needs anyway.
     *
     * @return list<class-string<DolibarrTool>>
     */
    public static function toolClasses(): array
    {
        if (self::$toolClasses !== null) {
            return self::$toolClasses;
        }

        $files = glob(dirname(__DIR__) . '/Tools/*/*.php') ?: [];
        sort($files, SORT_STRING);

        $classes = [];

        foreach ($files as $file) {
            $class = 'App\\Mcp\\Tools\\' . basename(dirname($file)) . '\\' . basename($file, '.php');

            if (is_subclass_of($class, DolibarrTool::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        return self::$toolClasses = $classes;
    }

    /**
     * Offer the discovered tools.
     */
    protected function boot(): void
    {
        $this->tools = self::toolClasses();
    }
}
