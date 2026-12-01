<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Providers;

use App\Support\Settings;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the Dolibarr access layer into the container.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class DolibarrServiceProvider extends ServiceProvider
{
    /**
     * Register the Dolibarr services.
     */
    public function register(): void
    {
        $this->app->scoped(Settings::class);
    }
}
