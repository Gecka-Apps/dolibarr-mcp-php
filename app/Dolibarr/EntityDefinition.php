<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use App\Dolibarr\Data\DolibarrVersion;
use Illuminate\Container\Container;
use Illuminate\Support\Str;

/**
 * What the server knows about one Dolibarr entity: the fields of each
 * tier, the sortable fields, the date fields, the line fields, the fields
 * returned only on request and the accepted statuses.
 *
 * Each entity has its own class in App\Dolibarr\Entities, named after the
 * entity in StudlyCase: "invoice_template" is InvoiceTemplate. Only the two
 * field sets are required; every other method defaults to nothing.
 *
 * A detail that differs between Dolibarr versions reads $this->version,
 * the version of the instance being served:
 * $this->version->pick(['14' => 't.fk_statut', '22' => 't.status']).
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
abstract class EntityDefinition
{
    /**
     * Fields kept on the lines of an invoice, an invoice template or an order.
     *
     * @var list<string>
     */
    public const array DOCUMENT_LINE_FIELDS = [
        'id', 'fk_product', 'product_ref', 'product_label', 'qty',
        'subprice', 'remise_percent', 'total_ht', 'total_tva', 'total_ttc',
        'tva_tx', 'product_type', 'description', 'date_start', 'date_end',
    ];

    /**
     * Date fields of DOCUMENT_LINE_FIELDS, by kind.
     *
     * @var array<string, string>
     */
    public const array DOCUMENT_LINE_DATES = [
        'date_start' => DolibarrDates::DATETIME,
        'date_end' => DolibarrDates::DATETIME,
    ];

    /**
     * Create the definition for the version of the instance.
     */
    public function __construct(protected DolibarrVersion $version) {}

    /**
     * Definition of an entity, or null when it has none.
     */
    public static function of(string $entity): ?self
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $entity) !== 1) {
            return null;
        }

        $class = __NAMESPACE__ . '\\Entities\\' . Str::studly($entity);

        return is_subclass_of($class, self::class) ? Container::getInstance()->make($class) : null;
    }

    /**
     * Fields of the summary tier, returned by list tools.
     *
     * @return list<string>
     */
    abstract public function summary(): array;

    /**
     * Fields of the standard tier, returned by search tools.
     *
     * @return list<string>
     */
    abstract public function standard(): array;

    /**
     * Fields of a tier: "summary", "standard", or "full", which keeps
     * every field. Null for the full tier and an unknown tier, meaning no
     * filtering.
     *
     * @return list<string>|null
     */
    public function fields(string $tier): ?array
    {
        return match ($tier) {
            'summary' => $this->summary(),
            'standard' => $this->standard(),
            default => null,
        };
    }

    /**
     * SQL column of each field a list can be sorted by, the default sort
     * first.
     *
     * Dolibarr list endpoints put "sortfield" straight into the ORDER BY of
     * their query, so a field maps to a column of the table the endpoint
     * selects from as "t", and anything else is an SQL error. The live
     * suite sorts by each one against a running Dolibarr.
     *
     * @return array<string, string>
     */
    public function sortColumns(): array
    {
        return [];
    }

    /**
     * Fields a list can be sorted by, the default first.
     *
     * @return list<string>
     */
    public function sortFields(): array
    {
        return array_keys($this->sortColumns());
    }

    /**
     * Timestamp fields, by kind: DolibarrDates::DATE for a date column,
     * DolibarrDates::DATETIME for a date-time column. Fields not listed
     * keep the raw timestamps Dolibarr sends.
     *
     * @return array<string, string>
     */
    public function dates(): array
    {
        return [];
    }

    /**
     * Fields kept on each line, whatever the tier or the fields asked for:
     * the API "properties" parameter does not reach the lines. Null keeps
     * the lines whole.
     *
     * @return list<string>|null
     */
    public function lineFields(): ?array
    {
        return null;
    }

    /**
     * Timestamp fields of the lines, by kind.
     *
     * @return array<string, string>
     */
    public function lineDates(): array
    {
        return [];
    }

    /**
     * Fields left out of every tier, returned only when the caller names
     * them.
     *
     * @return list<string>
     */
    public function requestedOnly(): array
    {
        return [];
    }

    /**
     * Values the status filter of the list endpoint accepts.
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        return [];
    }
}
