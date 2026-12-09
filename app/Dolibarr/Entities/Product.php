<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A product or a service (llx_product), as the products endpoints return
 * it. "status" is the on sale flag (tosell), "status_buy" the on purchase
 * flag (tobuy), "type" 0 for a product and 1 for a service.
 *
 * Dolibarr leaves the stock fields out for a user without the stock read
 * right.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class Product extends EntityDefinition
{
    /**
     * Value of "type" for each kind of product.
     *
     * @var array<string, int>
     */
    public const array TYPES = ['product' => 0, 'service' => 1];

    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'id', 'ref', 'label', 'price', 'price_ttc', 'tva_tx', 'status',
            'status_buy', 'type', 'stock_reel', 'barcode',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            'id', 'ref', 'label', 'description', 'price', 'price_ttc',
            'price_base_type', 'price_min', 'price_min_ttc', 'tva_tx',
            'status', 'status_buy', 'type', 'stock_reel', 'barcode', 'weight',
            'date_creation', 'date_modification',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function sortColumns(): array
    {
        return [
            'id' => 't.rowid',
            'ref' => 't.ref',
            'label' => 't.label',
            'price' => 't.price',
            'price_ttc' => 't.price_ttc',
            'tva_tx' => 't.tva_tx',
            'status' => 't.tosell',
            'status_buy' => 't.tobuy',
            'type' => 't.fk_product_type',
            'stock_reel' => 't.stock',
            'barcode' => 't.barcode',
            'date_creation' => 't.datec',
            'date_modification' => 't.tms',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'date_creation' => DolibarrDates::DATETIME,
            'date_modification' => DolibarrDates::DATETIME,
        ];
    }
}
