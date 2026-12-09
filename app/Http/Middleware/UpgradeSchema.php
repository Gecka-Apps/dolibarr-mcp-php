<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Middleware;

use App\Support\Release\SchemaUpgradeInProgressException;
use App\Support\Release\SchemaUpgrader;
use Closure;
use Illuminate\Contracts\Console\Kernel as Artisan;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Migrates the database of a deployed release before the first request
 * that runs a new version, the very first request of a site included.
 *
 * Registered first in the global stack, ahead of the session, which lives
 * in the database. A request that finds the migration still running after
 * the upgrader's wait answers 503 with a Retry-After header.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class UpgradeSchema
{
    /**
     * Seconds a client is asked to wait when the migration outlasts the
     * upgrader's wait.
     */
    public const RETRY_AFTER = 10;

    /**
     * Create the middleware.
     */
    public function __construct(
        protected SchemaUpgrader $upgrader,
        protected Artisan $artisan,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->upgrader->upgrade($this->migrate(...));
        } catch (SchemaUpgradeInProgressException) {
            abort(Response::HTTP_SERVICE_UNAVAILABLE, __('The server is being updated. Try again in a few seconds.'), [
                'Retry-After' => (string) self::RETRY_AFTER,
            ]);
        }

        return $next($request);
    }

    /**
     * Run the pending migrations.
     */
    protected function migrate(): void
    {
        $status = $this->artisan->call('migrate', ['--force' => true]);

        if ($status !== 0) {
            throw new RuntimeException('The database migration failed: ' . trim($this->artisan->output()));
        }
    }
}
