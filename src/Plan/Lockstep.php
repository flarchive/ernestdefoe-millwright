<?php

namespace ErnestDefoe\Millwright\Plan;

/**
 * Package families that must always sit on ONE version.
 *
 * Laravel splits illuminate/* out of one repository and tags them together,
 * and they call each other's newest code: illuminate/queue 13.48 with
 * illuminate/redis 13.46 is a 500 on every page (`Redis::idempotentpipeline()`).
 * Composer does not know that. Each package requires the others as `^13.0`, so
 * an update that lets illuminate/queue's dependencies move takes some of the
 * family to 13.48 and leaves the rest behind, and the next php-fpm restart
 * loads the mix (edonline, run r20261217-182621-9a84b6: 18 of 23 moved).
 *
 * symfony/* is not here: its packages are versioned and released to work
 * across minors of each other, and a mix there is normal.
 */
class Lockstep
{
    /** @var list<string> */
    public const FAMILIES = ['illuminate/'];

    /** Does the plan move (or add) any package of a lockstep family? */
    public static function moved(array $changes): bool
    {
        foreach ($changes as $change) {
            if ($change instanceof Change && $change->op !== Change::REMOVE && self::family($change->package) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every package of a lockstep family the lock (or vendor/composer/installed.json) holds.
     *
     * @param array<mixed> $lock
     * @return list<string>
     */
    public static function installed(array $lock): array
    {
        return array_keys(self::versions($lock));
    }

    /**
     * The family's packages, name => version, when they are NOT all on one
     * version; empty when they agree (or there is no such family installed).
     *
     * @param array<mixed> $lock
     * @return array<string,string>
     */
    public static function mixed(array $lock): array
    {
        $byFamily = [];

        foreach (self::versions($lock) as $name => $version) {
            $byFamily[(string) self::family($name)][$name] = $version;
        }

        $out = [];

        foreach ($byFamily as $members) {
            if (count(array_unique(array_map(fn ($v) => ltrim($v, 'vV'), $members))) > 1) {
                $out += $members;
            }
        }

        return $out;
    }

    /**
     * "illuminate/config 13.46.0, illuminate/queue 13.48.0, …", grouped by
     * version so the odd ones out are easy to see.
     *
     * @param array<string,string> $mixed
     */
    public static function describe(array $mixed): string
    {
        $byVersion = [];

        foreach ($mixed as $name => $version) {
            $byVersion[ltrim($version, 'vV')][] = $name;
        }

        uasort($byVersion, fn ($a, $b) => count($a) <=> count($b));
        $parts = [];

        foreach ($byVersion as $version => $names) {
            sort($names);
            $parts[] = $version.': '.implode(', ', $names);
        }

        return implode('; ', $parts);
    }

    protected static function family(string $name): ?string
    {
        foreach (self::FAMILIES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }

    /**
     * Both a composer.lock (packages + packages-dev) and an installed.json
     * (Composer 2's `{"packages": [...]}`, Composer 1's bare list).
     *
     * @param array<mixed> $lock
     * @return array<string,string>
     */
    protected static function versions(array $lock): array
    {
        $packages = array_is_list($lock)
            ? $lock
            : array_merge(array_values((array) ($lock['packages'] ?? [])), array_values((array) ($lock['packages-dev'] ?? [])));

        $out = [];

        foreach ($packages as $package) {
            if (is_array($package) && isset($package['name'], $package['version']) && self::family((string) $package['name']) !== null) {
                $out[(string) $package['name']] = (string) $package['version'];
            }
        }

        ksort($out);

        return $out;
    }
}
