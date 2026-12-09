<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Analytics;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\DolibarrDates;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use Carbon\CarbonImmutable;

/**
 * Selection of the customer invoices the sales tools count, with the rules
 * of FactureStats, the class behind the Dolibarr invoice statistics: every
 * invoice type but proforma, deposits unless FACTURE_DEPOSITS_ARE_JUST_PAYMENTS
 * is set, and every invoice past draft but those abandoned because another
 * invoice replaced them. Drafts, which FactureStats counts unless the
 * statistics page filters on a status, are left out.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
trait SalesStatistics
{
    /**
     * Window of the given number of months ending today in the time zone
     * of the Dolibarr server: from the day after the same date that many
     * months earlier, to today.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function window(int $months): array
    {
        $to = app(DolibarrDates::class)->today();

        return [$to->subMonthsNoOverflow($months)->addDay(), $to];
    }

    /**
     * WHERE conditions on the invoice table, aliased f, selecting the
     * invoices counted as sales and dated within the window, with their
     * bindings and whether deposit invoices are among them.
     *
     * @return array{0: string, 1: list<int|string>, 2: bool}
     *
     * @throws SqlUnavailableException
     */
    protected function salesConditions(SqlGateway $sql, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $deposits = ! $this->depositsArePayments($sql);
        $types = $deposits ? '0, 1, 2, 3, 5' : '0, 1, 2, 5';

        $conditions = <<<SQL
            f.entity = ?
              AND f.fk_statut > 0
              AND (f.fk_statut <> 3 OR f.close_code <> 'replaced')
              AND f.type IN ({$types})
              AND f.datef BETWEEN ? AND ?
            SQL;

        return [$conditions, [$sql->entity(), $from->toDateString(), $to->toDateString()], $deposits];
    }

    /**
     * Whether FACTURE_DEPOSITS_ARE_JUST_PAYMENTS is set for the entity,
     * the value of the entity overriding the one shared by all, read as
     * getDolGlobalString() is tested: anything but empty and "0".
     *
     * @throws SqlUnavailableException
     */
    protected function depositsArePayments(SqlGateway $sql): bool
    {
        $rows = $sql->select(<<<SQL
            SELECT c.value
            FROM {$sql->prefix()}const c
            WHERE c.name = 'FACTURE_DEPOSITS_ARE_JUST_PAYMENTS' AND c.entity IN (0, ?)
            ORDER BY c.entity DESC
            LIMIT 1
            SQL, [$sql->entity()]);

        $value = (string) ($rows[0]['value'] ?? '');

        return $value !== '' && $value !== '0';
    }
}
