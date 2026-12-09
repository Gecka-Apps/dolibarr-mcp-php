<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Customers;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Searches the suppliers by name or alias.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_suppliers')]
#[Description('Search suppliers by name or alias: the third parties flagged as supplier (fournisseur 1) whose name or alias contains the query. Same as search_customers, restricted to suppliers.')]
class SearchSuppliers extends ThirdPartySearch
{
    /**
     * {@inheritDoc}
     */
    protected function kind(): string
    {
        return '(t.fournisseur:=:1)';
    }
}
