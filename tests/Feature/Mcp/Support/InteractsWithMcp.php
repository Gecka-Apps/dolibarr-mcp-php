<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Mcp\Support;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Contracts\VersionResolver;
use App\Dolibarr\Data\DolibarrIdentity;
use App\Dolibarr\Data\DolibarrVersion;
use App\Dolibarr\DolibarrDates;
use App\Mcp\McpContext;
use App\Models\User;
use DateTimeZone;

/**
 * Binds a fake Dolibarr client, SQL gateway and version resolver and an
 * authenticated MCP context, so the server can be exercised without the
 * HTTP layer.
 *
 * Responses are shaped by the real shaper, with the time zone of the
 * instance the fixtures were recorded from, whose version the instance
 * reports.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait InteractsWithMcp
{
    protected FakeDolibarrClient $dolibarr;

    protected FakeSqlGateway $sql;

    /**
     * Bind the fake client, SQL gateway and version resolver.
     */
    protected function fakeDolibarr(bool $sqlConfigured = true): void
    {
        $this->dolibarr = new FakeDolibarrClient();
        $this->sql = new FakeSqlGateway(configured: $sqlConfigured);

        $this->app->instance(SqlGateway::class, $this->sql);
        $this->app->instance(VersionResolver::class, new FakeVersionResolver($this->fixtureVersion()));
        $this->app->instance(DolibarrDates::class, new DolibarrDates(new DateTimeZone($this->dolibarrFixture('meta')['timezone'])));
    }

    /**
     * Decoded fixture of tests/Fixtures/Dolibarr, named "<entity>/<answer>":
     * an anonymized answer of a real Dolibarr, recorded by the live suite.
     * "meta" describes the instance they come from.
     */
    protected function dolibarrFixture(string $name): mixed
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/Dolibarr/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Version of the instance the fixtures were recorded from.
     */
    protected function fixtureVersion(): DolibarrVersion
    {
        return DolibarrVersion::parse($this->dolibarrFixture('meta')['dolibarr_version'] ?? null);
    }

    /**
     * Stored user, read back so the permission columns left to their
     * database default are populated.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function mcpUser(array $attributes = []): User
    {
        return User::factory()->create($attributes)->refresh();
    }

    /**
     * Dolibarr identity of a local user holding the given rights.
     *
     * @param  list<string>  $rights
     */
    protected function identityOf(User $user, array $rights = [], bool $admin = false): DolibarrIdentity
    {
        return new DolibarrIdentity($user->dolibarr_id, $user->login, $user->name, $user->email, $admin, $rights);
    }

    /**
     * Make the user the caller of the current request, on an instance of
     * the given version, that of the fixtures by default.
     *
     * @param  list<string>  $rights
     */
    protected function actAsMcpUser(User $user, array $rights = [], ?DolibarrVersion $version = null, bool $admin = false): void
    {
        $this->app->instance(McpContext::class, new McpContext($user, $this->identityOf($user, $rights, $admin), $this->dolibarr, $version ?? $this->fixtureVersion()));
    }
}
