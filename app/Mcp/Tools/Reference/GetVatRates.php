<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Reference;

use App\Enums\ToolCategory;
use App\Mcp\Attributes\RequiresDolibarr;
use App\Mcp\McpContext;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * Lists the tax rates of the Dolibarr tax dictionary.
 *
 * The dictionary endpoint appears in Dolibarr 23 and checks no right.
 * Without a country it reads the country of the company itself.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Name('get_vat_rates')]
#[Description('List the tax rates (VAT, or TGC in New Caledonia) of the Dolibarr tax dictionary, by default the active rates of the company\'s own country: the rates that apply to its invoices and orders. Call this before setting the tva_tx of a line, and use one of the returned taux values instead of guessing. Each rate gives taux (the rate in percent), code, type_vat (0 sales and purchases, 1 sales only, 2 purchases only), fk_pays (country ID), the local taxes and a note.')]
#[RequiresDolibarr(min: '23')]
class GetVatRates extends DolibarrTool
{
    /**
     * Columns kept on each rate. use_default exists from Dolibarr 24.
     */
    private const array FIELDS = [
        'rowid', 'code', 'taux', 'type_vat', 'fk_pays', 'localtax1',
        'localtax1_type', 'localtax2', 'localtax2_type', 'note', 'active',
        'use_default',
    ];

    /**
     * Rates read in one call, well above what a country defines.
     */
    private const int LIMIT = 100;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Read;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'country_id' => $schema->integer()
                ->min(1)
                ->description('Numeric Dolibarr country ID to read the rates of. Default: the country of the company.'),
            'include_inactive' => $schema->boolean()
                ->description('Also return the rates disabled in the dictionary (default: false)')
                ->default(false),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function run(Request $request, McpContext $context): Response
    {
        $rates = $context->client->list('setup/dictionary/vat', [
            'limit' => self::LIMIT,
            'active' => $request->boolean('include_inactive') ? -1 : 1,
            'fk_country' => $request->filled('country_id') ? $request->integer('country_id') : null,
        ]);

        $items = array_values(array_map(
            fn(mixed $rate): mixed => is_array($rate) ? array_intersect_key($rate, array_flip(self::FIELDS)) : $rate,
            $rates,
        ));

        return $this->json(['count' => count($items), 'items' => $items]);
    }
}
