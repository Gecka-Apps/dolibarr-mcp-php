<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Customers;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Searches the customers by name or alias.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('search_customers')]
#[Description('Search customers by name or alias: the third parties flagged as customer or prospect whose name or alias contains the query; the client field tells which (1 customer, 2 prospect, 3 both). Use this to find a customer from a name instead of paging through get_customers. Pay attention to legal suffixes and near matches (e.g. "SARL" vs "SAS"). Third parties that are only suppliers are not returned.')]
class SearchCustomers extends ThirdPartySearch
{
    /**
     * {@inheritDoc}
     */
    protected function kind(): string
    {
        return '(t.client:>:0)';
    }
}
