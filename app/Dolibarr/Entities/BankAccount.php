<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\EntityDefinition;

/**
 * A bank or cash account (llx_bank_account), as the bankaccounts endpoint
 * returns it.
 *
 * The tiers leave out the account numbers, the owner and the balance.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class BankAccount extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return ['id', 'ref', 'label', 'type', 'currency_code'];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return ['id', 'ref', 'label', 'type', 'currency_code', 'bank', 'clos'];
    }
}
