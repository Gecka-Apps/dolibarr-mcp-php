<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Dolibarr\Data;

use Stringable;

/**
 * Version of a Dolibarr instance, as GET status reports it ("23.0.3",
 * "24.0.0-beta"), or an unknown version.
 *
 * Bounds compare on the components they give: "23" covers every 23.x.y,
 * "20.0" every 20.0.y. A pre-release suffix is ignored, so "24.0.0-beta"
 * is 24.0.0.
 *
 * An unknown version counts as the newest Dolibarr: it is at least any
 * bound, at most none, and picks the newest variant.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
final readonly class DolibarrVersion implements Stringable
{
    /**
     * Numeric components, empty for an unknown version.
     *
     * @var list<int>
     */
    private array $components;

    /**
     * @param  string|null  $value  Version as Dolibarr reports it; null or anything that does not start
     *                              with a version number gives an unknown version
     */
    public function __construct(public ?string $value = null)
    {
        $this->components = self::components($value ?? '');
    }

    /**
     * Version of an answer value, unknown unless it is a version string.
     */
    public static function parse(mixed $value): self
    {
        return new self(is_string($value) && self::components($value) !== [] ? trim($value) : null);
    }

    /**
     * Whether the version was read from the instance.
     */
    public function known(): bool
    {
        return $this->components !== [];
    }

    /**
     * Whether the instance runs this version or a newer one.
     */
    public function atLeast(string $bound): bool
    {
        return ! $this->known() || $this->compare($bound) >= 0;
    }

    /**
     * Whether the instance runs this version or an older one.
     */
    public function atMost(string $bound): bool
    {
        return $this->known() && $this->compare($bound) <= 0;
    }

    /**
     * Whether the version lies within both bounds, a null bound leaving
     * that side open.
     */
    public function within(?string $min, ?string $max): bool
    {
        return ($min === null || $this->atLeast($min)) && ($max === null || $this->atMost($max));
    }

    /**
     * Value of the newest variant the instance runs, the variants being
     * keyed by the version that introduced them:
     * pick(['14' => 'fk_statut', '22.0' => 'status']).
     *
     * An instance older than every key gets the oldest variant.
     *
     * @template T
     *
     * @param  non-empty-array<int|string, T>  $variants
     * @return T
     */
    public function pick(array $variants): mixed
    {
        $bounds = array_map(strval(...), array_keys($variants));
        usort($bounds, fn(string $a, string $b): int => self::order(self::components($a), self::components($b)));

        $chosen = $bounds[0];

        foreach ($bounds as $bound) {
            if ($this->atLeast($bound)) {
                $chosen = $bound;
            }
        }

        return $variants[$chosen];
    }

    /**
     * The version as reported, or "unknown".
     */
    public function __toString(): string
    {
        return $this->known() ? (string) $this->value : 'unknown';
    }

    /**
     * Compare the version with a bound, on the components the bound gives.
     */
    private function compare(string $bound): int
    {
        $bound = self::components($bound);

        return self::order(array_slice(array_pad($this->components, count($bound), 0), 0, count($bound)), $bound);
    }

    /**
     * Numeric components of a version string, empty when it does not
     * start with a number.
     *
     * @return list<int>
     */
    private static function components(string $version): array
    {
        if (preg_match('/^\s*v?(\d+(?:\.\d+)*)/', $version, $match) !== 1) {
            return [];
        }

        return array_map(intval(...), explode('.', $match[1]));
    }

    /**
     * Order two component lists, a missing component counting as 0.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    private static function order(array $a, array $b): int
    {
        $length = max(count($a), count($b));

        return array_pad($a, $length, 0) <=> array_pad($b, $length, 0);
    }
}
