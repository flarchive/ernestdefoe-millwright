<?php

namespace ErnestDefoe\Millwright\Plan;

/**
 * What changed between two composer.lock files.
 *
 * This is why an update here is cheap. Composer's own install path rebuilds a
 * whole tree; comparing locks says that exactly three packages moved, so exactly
 * three get downloaded and exactly three get replaced. Everything the design
 * claims — a rollback proportional to the change, an apply measured in renames
 * rather than minutes — follows from the plan being this specific.
 *
 * It is also the screen people see before they commit to anything. "Upgrading
 * fof/pwa, and pulling psr/clock in with it, because fof/pwa 2.0.0-beta.4
 * requires it" is a sentence somebody can make a decision about. A progress bar
 * is not.
 */
class LockDiff
{
    /**
     * @param array<string,mixed> $before the current composer.lock, decoded
     * @param array<string,mixed> $after  the lock Composer would write
     * @return list<Change>
     */
    public function between(array $before, array $after): array
    {
        $old = $this->index($before);
        $new = $this->index($after);

        $changes = [];

        foreach ($new as $name => $version) {
            if (! isset($old[$name])) {
                $changes[] = new Change(Change::ADD, $name, null, $version);
            } elseif ($old[$name] !== $version) {
                $changes[] = new Change(Change::REPLACE, $name, $old[$name], $version);
            }
        }

        foreach ($old as $name => $version) {
            if (! isset($new[$name])) {
                $changes[] = new Change(Change::REMOVE, $name, $version, null);
            }
        }

        /*
         * Sorted by package name so the plan a user approves is the plan that
         * runs. Composer's ordering is not stable between invocations, and a
         * resumed run re-derives this list and carries on at a saved index — if
         * the order moved, it would redo one package and skip another.
         */
        usort($changes, fn (Change $a, Change $b) => strcmp($a->package, $b->package));

        return $changes;
    }

    /**
     * Where each changed package can be downloaded from, and what it should
     * hash to.
     *
     * @param array<string,mixed> $after
     * @return array<string,array{url:string,type:string,reference:?string,shasum:?string}>
     */
    public function sources(array $after): array
    {
        $out = [];

        foreach ($this->packages($after) as $package) {
            $dist = $package['dist'] ?? null;

            if (! self::hasArchive($package)) {
                // A source-only package, or a folder on this server: see withoutArchive().
                continue;
            }

            $out[(string) $package['name']] = [
                'url' => (string) $dist['url'],
                'type' => (string) ($dist['type'] ?? 'zip'),
                'reference' => isset($dist['reference']) ? (string) $dist['reference'] : null,
                'shasum' => isset($dist['shasum']) && $dist['shasum'] !== '' ? (string) $dist['shasum'] : null,
            ];
        }

        return $out;
    }

    /**
     * The packages this plan adds or moves that have no archive to download:
     * a git source only (Packagist builds archives for GitHub, GitLab and
     * Bitbucket and nothing else), or a path repository. Each needs an address
     * worked out from its source, or the plan has to stop before anything is
     * downloaded or moved. Left alone, nothing fetched them and apply failed
     * on them with "Nothing staged", putting the whole run back.
     *
     * @param list<Change> $changes
     * @param array<string,mixed> $after
     * @return array<string,array<string,mixed>> package => its entry in the lock, in plan order
     */
    public function withoutArchive(array $changes, array $after): array
    {
        $locked = [];

        foreach ($this->packages($after) as $package) {
            if (isset($package['name'])) {
                $locked[(string) $package['name']] = $package;
            }
        }

        $out = [];

        foreach ($changes as $change) {
            $package = $locked[$change->package] ?? null;

            if ($change->op !== Change::REMOVE && is_array($package) && ! self::hasArchive($package) && ! self::isMetapackage($package)) {
                $out[$change->package] = $package;
            }
        }

        return $out;
    }

    /**
     * The metapackages in a lock: metadata only, with no files in vendor/.
     *
     * @param array<string,mixed> $lock
     * @return list<string>
     */
    public function metapackages(array $lock): array
    {
        return array_values(array_map(
            fn (array $package) => (string) $package['name'],
            array_filter($this->packages($lock), fn (array $package) => isset($package['name']) && self::isMetapackage($package))
        ));
    }

    /** @param array<string,mixed> $package */
    public static function isMetapackage(array $package): bool
    {
        return strtolower((string) ($package['type'] ?? '')) === 'metapackage';
    }

    /** @param array<string,mixed> $package */
    public static function isPath(array $package): bool
    {
        return strtolower((string) ($package['dist']['type'] ?? '')) === 'path';
    }

    /** @param array<string,mixed> $package */
    protected static function hasArchive(array $package): bool
    {
        $dist = $package['dist'] ?? null;

        return is_array($dist) && ! empty($dist['url']) && ! self::isPath($package);
    }

    /** @return array<string,string> package => version */
    protected function index(array $lock): array
    {
        $out = [];

        foreach ($this->packages($lock) as $package) {
            if (isset($package['name'], $package['version'])) {
                $out[(string) $package['name']] = (string) $package['version'];
            }
        }

        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     *
     * Both sections, because a dev dependency that moves still changes what is
     * on disk, and a plan that omitted it would be wrong about what it is about
     * to do.
     */
    protected function packages(array $lock): array
    {
        return array_merge(
            array_values((array) ($lock['packages'] ?? [])),
            array_values((array) ($lock['packages-dev'] ?? []))
        );
    }
}
