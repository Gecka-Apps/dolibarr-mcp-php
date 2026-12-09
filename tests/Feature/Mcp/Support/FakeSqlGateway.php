<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Mcp\Support;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use Closure;

/**
 * SQL gateway recording the queries it receives and answering with fixed
 * rows.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class FakeSqlGateway implements SqlGateway
{
    /** @var list<array{sql: string, bindings: array<int|string, scalar|null>}> */
    public array $queries = [];

    /**
     * @param  list<array<string, mixed>>  $rows  Rows of every query, unless $answer is set
     * @param  (Closure(string, array<int|string, scalar|null>): list<array<string, mixed>>)|null  $answer  Rows of a query, from its SQL and bindings
     */
    public function __construct(
        public bool $configured = true,
        public array $rows = [],
        public ?SqlUnavailableException $failure = null,
        public ?Closure $answer = null,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function configured(): bool
    {
        return $this->configured;
    }

    /**
     * {@inheritDoc}
     */
    public function prefix(): string
    {
        return 'llx_';
    }

    /**
     * {@inheritDoc}
     */
    public function entity(): int
    {
        return 2;
    }

    /**
     * {@inheritDoc}
     */
    public function select(string $sql, array $bindings = []): array
    {
        $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->answer !== null ? ($this->answer)($sql, $bindings) : $this->rows;
    }
}
