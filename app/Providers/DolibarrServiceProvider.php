<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Providers;

use App\Dolibarr\ApiIdentityResolver;
use App\Dolibarr\Contracts\DolibarrClientFactory;
use App\Dolibarr\Contracts\IdentityResolver;
use App\Dolibarr\Contracts\ResponseShaper;
use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\FieldSetResponseShaper;
use App\Dolibarr\RestClientFactory;
use App\Dolibarr\Sql\PdoSqlGateway;
use App\Dolibarr\StatusVersionResolver;
use App\Mcp\McpContext;
use App\Support\Settings;
use DateTimeZone;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the Dolibarr access layer into the container.
 *
 * Services that read the settings are scoped, like Settings itself, so a
 * long-running worker never carries them from one request to the next.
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
        $this->app->scoped(DolibarrClientFactory::class, RestClientFactory::class);
        $this->app->scoped(IdentityResolver::class, ApiIdentityResolver::class);
        $this->app->scoped(SqlGateway::class, PdoSqlGateway::class);
        $this->app->scoped(ResponseShaper::class, FieldSetResponseShaper::class);
        $this->app->scoped(DolibarrDates::class, fn(Application $app): DolibarrDates => new DolibarrDates(
            new DateTimeZone($app->make(Settings::class)->dolibarrTimezone() ?? 'UTC'),
        ));
        $this->app->scoped(VersionResolver::class, StatusVersionResolver::class);

        // Resolved anew each time, from the context of the MCP request
        // being served, for the tools and the entity definitions.
        $this->app->bind(DolibarrVersion::class, fn(): DolibarrVersion => McpContext::current()->version ?? new DolibarrVersion());
    }
}
