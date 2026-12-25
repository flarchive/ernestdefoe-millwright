<?php

namespace ErnestDefoe\Millwright\Plan;

use Composer\Semver\VersionParser;

/**
 * Trying a Flarum beta or RC: the requirements that let one resolve.
 *
 * A forum that prefers stable releases (`prefer-stable: true`, which is what
 * Flarum's own skeleton sets) never moves to a pre-release through
 * `composer update`: Composer keeps the newest stable version that satisfies
 * `^2.0`. And a forum on `minimum-stability: stable` refuses the pre-release
 * outright. Neither setting is changed here, because both protect every other
 * package on the forum.
 *
 * Instead the requirements of the packages in this update say it, one by one:
 *
 *   - flarum/core is required at `^<target>`. A constraint that names a
 *     pre-release lets Composer install that stability for this one package,
 *     and `^` keeps the stable release that follows it allowed.
 *   - Everything coming along with it (what the new core refuses, and what
 *     needs a newer release for it) gets the target's stability flag on its
 *     own requirement, `^2.0` becoming `^2.0@beta`: fof/pwa has only a beta
 *     that works with 2.1.0-beta.3.
 *   - Flarum's own extensions (Plan\CoreUpgrade::bundled) are required at
 *     `^<target>` like core: they are released with it, and a flag alone
 *     leaves a `*` requirement on the stable 2.0.x that prefer-stable keeps.
 *   - Millwright and Flarum's Extension Manager are left to Plan\HandOver,
 *     which removes one and requires the other at `^<target>`.
 *
 * composer.json is saved before the run edits it, so Undo puts every one of
 * these back (Ernest asked for stable, beta and RC in the panel in place of
 * the nightly build, 2026-12-06).
 */
final class CorePrerelease
{
    /** The stabilities the panel offers to try. Alpha and dev builds are not. */
    public const OFFERED = ['beta', 'RC'];

    /**
     * @param array<string,mixed> $composerJson the forum's composer.json
     * @param list<string> $packages everything in this update
     * @param list<string> $bundled the ones among them Flarum releases with its core
     * @return array<string,string> package => the requirement it is given
     */
    public static function requirements(array $composerJson, string $target, array $packages, array $bundled = []): array
    {
        $version = ltrim($target, 'vV');
        $flag = VersionParser::parseStability($version);
        $require = (array) ($composerJson['require'] ?? []);
        $out = ['flarum/core' => '^'.$version];

        foreach ($packages as $package) {
            if (in_array($package, $bundled, true)) {
                $out[$package] = '^'.$version;

                continue;
            }

            $constraint = $require[$package] ?? null;

            // Already flagged, or a branch: it says what it wants already.
            if (in_array($package, ['flarum/core', HandOver::MILLWRIGHT, HandOver::EXTENSION_MANAGER], true)
                || ! is_string($constraint) || str_contains($constraint, '@') || str_contains($constraint, 'dev')) {
                continue;
            }

            $out[$package] = $constraint.'@'.$flag;
        }

        return $out;
    }

    /**
     * The newest beta or RC above `$above` (the stable release on offer, or
     * the installed version), or null. Never one below a stable release the
     * forum can already have, and never from a forum tracking a branch.
     *
     * @param list<string> $versions
     */
    public static function newest(array $versions, string $above): ?string
    {
        if (str_starts_with($above, 'dev-') || str_contains($above, '-dev')) {
            return null;
        }

        $newest = null;

        foreach ($versions as $v) {
            $plain = ltrim($v, 'vV');

            if (str_contains($v, 'dev') || ! in_array(VersionParser::parseStability($plain), self::OFFERED, true)
                || version_compare($plain, ltrim($above, 'vV'), '<=')) {
                continue;
            }

            if ($newest === null || version_compare($plain, ltrim($newest, 'vV'), '>')) {
                $newest = $v;
            }
        }

        return $newest;
    }
}
