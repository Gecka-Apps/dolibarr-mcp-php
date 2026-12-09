<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr;

use App\Dolibarr\Contracts\ResponseShaper;

/**
 * Response shaper driven by the entity definitions.
 *
 * Each entity has three tiers: "summary" for lists, "standard" for search
 * results and "full" for a single record, which keeps everything. The
 * entity name alone selects the summary tier; a suffix selects another
 * one: "invoice:standard", "invoice:full".
 *
 * The API "properties" parameter does not reach sub-objects, so the lines
 * of an entity with line fields are always reduced here to those fields,
 * whatever the tier or the fields asked for.
 *
 * Fields returned on request only are left out unless the caller names
 * them. Timestamps of the date fields are turned into dates and
 * date-times. An entity without a definition is returned as it is.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class FieldSetResponseShaper implements ResponseShaper
{
    /**
     * Create the shaper.
     */
    public function __construct(protected DolibarrDates $dates) {}

    /**
     * {@inheritDoc}
     *
     * Lists are shaped item by item. Anything that is not an object or a
     * list of objects is returned untouched.
     */
    public function shape(string $entity, mixed $data, ?array $fields = null): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        [$name, $tier] = $this->parse($entity);
        $definition = EntityDefinition::of($name);
        $custom = $this->customFields($fields);

        if ($custom === null) {
            $hidden = array_flip($definition?->requestedOnly() ?? []);
            $set = $definition?->fields($tier);
            $keep = fn(array $object): array => array_diff_key($set === null ? $object : array_intersect_key($object, array_flip($set)), $hidden);
        } else {
            $keep = fn(array $object): array => array_intersect_key($object, array_flip($custom));
        }

        $dates = $definition?->dates() ?? [];
        $lineFields = $definition?->lineFields();
        $lineDates = $definition?->lineDates() ?? [];
        $shapeOne = fn(array $object): array => $this->shapeOne($keep($object), $dates, $lineFields, $lineDates);

        if (array_is_list($data)) {
            return array_map(
                fn(mixed $item): mixed => is_array($item) && ! array_is_list($item) ? $shapeOne($item) : $item,
                $data,
            );
        }

        return $shapeOne($data);
    }

    /**
     * {@inheritDoc}
     *
     * Dolibarr filters the top-level properties only: "lines" keeps the
     * lines whole.
     */
    public function properties(string $entity, ?array $fields = null): ?string
    {
        [$name, $tier] = $this->parse($entity);
        $keep = $this->customFields($fields) ?? EntityDefinition::of($name)?->fields($tier);

        return $keep === null ? null : implode(',', $keep);
    }

    /**
     * Format the dates of one object already reduced to its fields, and
     * reduce its lines.
     *
     * @param  array<mixed>  $object
     * @param  array<string, string>  $dates
     * @param  list<string>|null  $lineFields  Null keeps the lines whole
     * @param  array<string, string>  $lineDates
     * @return array<mixed>
     */
    protected function shapeOne(array $object, array $dates, ?array $lineFields, array $lineDates): array
    {
        $object = $this->formatDates($object, $dates);

        if ($lineFields !== null && isset($object['lines']) && is_array($object['lines'])) {
            $object['lines'] = array_map(
                fn(mixed $line): mixed => is_array($line)
                    ? $this->formatDates(array_intersect_key($line, array_flip($lineFields)), $lineDates)
                    : $line,
                $object['lines'],
            );
        }

        return $object;
    }

    /**
     * Turn the timestamp fields of an object into dates and date-times.
     *
     * @param  array<mixed>  $object
     * @param  array<string, string>  $kinds
     * @return array<mixed>
     */
    protected function formatDates(array $object, array $kinds): array
    {
        foreach (array_intersect_key($kinds, $object) as $field => $kind) {
            $object[$field] = $this->dates->as($kind, $object[$field]);
        }

        return $object;
    }

    /**
     * Split "invoice:standard" into entity and tier, the tier defaulting
     * to summary.
     *
     * @return array{string, string}
     */
    protected function parse(string $entity): array
    {
        [$name, $tier] = array_pad(explode(':', $entity, 2), 2, 'summary');

        return [trim($name), trim($tier)];
    }

    /**
     * Caller fields, trimmed and without blanks. Null when none remain,
     * so the entity default applies.
     *
     * @param  list<string>|null  $fields
     * @return list<string>|null
     */
    protected function customFields(?array $fields): ?array
    {
        if ($fields === null) {
            return null;
        }

        $fields = array_values(array_filter(array_map(trim(...), $fields), fn(string $field): bool => $field !== ''));

        return $fields === [] ? null : $fields;
    }
}
