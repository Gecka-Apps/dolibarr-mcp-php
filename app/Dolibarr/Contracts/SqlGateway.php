<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Contracts;

use App\Dolibarr\Exceptions\SqlUnavailableException;

/**
 * Read-only access to the Dolibarr database, for what the REST API cannot
 * answer (sales analytics, general ledger).
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
interface SqlGateway
{
    /**
     * Whether a database connection is configured.
     */
    public function configured(): bool;

    /**
     * Table prefix of the Dolibarr instance ("llx_").
     */
    public function prefix(): string;

    /**
     * Entity the queries are restricted to.
     */
    public function entity(): int;

    /**
     * Run a SELECT with bound parameters.
     *
     * @param  array<int|string, scalar|null>  $bindings
     * @return list<array<string, mixed>>
     *
     * @throws SqlUnavailableException when the database is not configured or unreachable
     */
    public function select(string $sql, array $bindings = []): array;
}
