<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Discover\Compatibility;

/**
 * A package's Packagist p2 entries read into what the update check keeps: its
 * versions, each one's GitHub release page, flarum/core requirement and
 * conflicts. Moved out of UpdateCheck as is (2026-12-18).
 */
final class PackagistEntries
{
    /**
     * The versions in a Packagist p2 response, and each one's GitHub release.
     *
     * p2 is MINIFIED: each entry repeats only what changed since the one
     * before it, and `__unset` removes a key. `source` is usually given once, on
     * the first entry, so reading each entry on its own found a repository for
     * the newest version and nothing for the rest. Expanded by
     * Compatibility::expand(), as Composer's MetadataMinifier does.
     *
     * The tag is the version as written (`v1.2.0` or `1.2.0`), which is the
     * name Packagist read from the repository.
     *
     * @param list<array<string,mixed>> $entries
     * @return array{0: list<string>, 1: array<string,string>, 2: array<string,string>, 3: array<string,array<string,string>>}
     *         versions, release links, each version's flarum/core requirement, and each version's conflicts
     */
    public static function read(array $entries): array
    {
        $versions = [];
        $notes = [];
        $core = [];
        $conflicts = [];

        foreach (Compatibility::expand(array_values(array_filter($entries, 'is_array')), 'composer/2.0') as $entry) {
            if (! isset($entry['version'])) {
                continue;
            }

            $version = (string) $entry['version'];
            $versions[] = $version;

            if (is_string($needs = $entry['require']['flarum/core'] ?? null)) {
                $core[$version] = $needs === 'self.version' ? $version : $needs;
            }

            if (is_array($entry['conflict'] ?? null)) {
                $conflicts[$version] = array_filter($entry['conflict'], fn ($c, $p) => is_string($c) && is_string($p), ARRAY_FILTER_USE_BOTH);
            }

            $url = self::releaseUrl((string) ($entry['source']['url'] ?? ''), $version);

            if ($url !== null) {
                $notes[$version] = $url;
            }
        }

        return [$versions, $notes, $core, $conflicts];
    }

    /**
     * A tagged version's release page on GitHub, or null for anything else: a
     * branch has no release, and other hosts lay their pages out differently.
     */
    public static function releaseUrl(string $sourceUrl, string $version): ?string
    {
        if (UpdateCheck::tracksABranch($version)
            || ! preg_match('#^(?:https?://|git@)github\.com[/:]([\w.-]+)/([\w.-]+?)(?:\.git)?/?$#', $sourceUrl, $m)) {
            return null;
        }

        return 'https://github.com/'.$m[1].'/'.$m[2].'/releases/tag/'.rawurlencode($version);
    }
}
