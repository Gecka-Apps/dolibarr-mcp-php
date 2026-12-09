<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Entities;

use App\Dolibarr\DolibarrDates;
use App\Dolibarr\EntityDefinition;

/**
 * A supplier price of a product (llx_product_fournisseur_price), as
 * products/{id}/purchase_prices returns it.
 *
 * Each entry also carries the properties of the product, "id" included,
 * so the price is identified by "product_fourn_price_id".
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class PurchasePrice extends EntityDefinition
{
    /**
     * {@inheritDoc}
     */
    public function summary(): array
    {
        return [
            'product_fourn_price_id', 'fourn_id', 'fourn_name', 'fourn_ref',
            'fourn_qty', 'fourn_price', 'fourn_unitprice', 'fourn_tva_tx',
            'fourn_remise_percent', 'fourn_charges', 'fk_availability',
            'delivery_time_days', 'fourn_multicurrency_code',
            'fourn_multicurrency_price', 'fourn_multicurrency_unitprice',
            'desc_supplier', 'fourn_date_creation', 'fourn_date_modification',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function standard(): array
    {
        return [
            ...$this->summary(),
            'product_ref', 'fourn_remise', 'fourn_tva_npr',
            'fourn_multicurrency_tx', 'supplier_reputation', 'fourn_barcode',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function dates(): array
    {
        return [
            'fourn_date_creation' => DolibarrDates::DATETIME,
            'fourn_date_modification' => DolibarrDates::DATETIME,
        ];
    }
}
