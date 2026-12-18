<?php

namespace ErnestDefoe\Millwright\Plan;

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;

/**
 * The run that replaces Millwright with Flarum's Extension Manager (2.1).
 *
 * Its swap removes Millwright's files, so from the next request only the
 * Extension Manager can carry the run on (it reads storage/millwright and
 * answers Millwright's routes), and only if it is enabled. Flarum does not
 * enable a newly installed extension, so the swap step enables it, in place of
 * Millwright, before the forum reopens (2.1.0-beta.3 rehearsal: it stayed off).
 *
 * "Update Flarum" to 2.1 or newer plans that run itself, when the admin says
 * yes to it: the Extension Manager is required and Millwright removed in the
 * same resolve as Flarum, so no composer.json is ever edited by hand.
 */
class HandOver
{
    public const MILLWRIGHT = 'ernestdefoe/millwright';

    public const MILLWRIGHT_ID = 'ernestdefoe-millwright';

    public const EXTENSION_MANAGER = 'flarum/extension-manager';

    public const EXTENSION_MANAGER_ID = 'flarum-extension-manager';

    /** @param list<Change> $plan */
    public static function applies(array $plan): bool
    {
        $adds = $removes = false;

        foreach ($plan as $change) {
            $adds = $adds || ($change->package === self::EXTENSION_MANAGER && $change->op !== Change::REMOVE);
            $removes = $removes || ($change->package === self::MILLWRIGHT && $change->op === Change::REMOVE);
        }

        return $adds && $removes;
    }

    /**
     * @param list<string> $enabled the extensions_enabled setting
     * @return list<string>
     */
    public static function enabled(array $enabled): array
    {
        $enabled = array_values(array_filter($enabled, fn ($id) => $id !== self::MILLWRIGHT_ID));

        if (! in_array(self::EXTENSION_MANAGER_ID, $enabled, true)) {
            $enabled[] = self::EXTENSION_MANAGER_ID;
        }

        return $enabled;
    }

    /**
     * Whether updating Flarum to $target should hand over: Flarum 2.1 or newer
     * (its pre-releases too), Millwright installed, the Extension Manager not.
     *
     * @param list<array<string,mixed>> $lockPackages composer.lock's packages
     */
    public static function due(array $lockPackages, string $target): bool
    {
        try {
            $version = (new VersionParser())->normalize($target);
        } catch (\UnexpectedValueException) {
            return false;
        }

        $names = array_column($lockPackages, 'name');

        return Comparator::greaterThanOrEqualTo($version, '2.1.0.0-dev')
            && in_array(self::MILLWRIGHT, $names, true)
            && ! in_array(self::EXTENSION_MANAGER, $names, true);
    }

    /**
     * The Extension Manager's requirement: the target's own minor line, or the
     * target itself when it is a pre-release (`^2.1` would never admit a beta).
     */
    public static function requirement(string $target): string
    {
        $target = ltrim($target, 'vV');

        if (VersionParser::parseStability($target) !== 'stable') {
            return '^'.$target;
        }

        return preg_match('/^(\d+)\.(\d+)/', $target, $m) === 1 ? '^'.$m[1].'.'.$m[2] : '^'.$target;
    }

    /**
     * composer.json with the Extension Manager required and Millwright removed.
     *
     * @param array<string,mixed> $json
     * @return array<string,mixed>
     */
    public static function edit(array $json, string $target): array
    {
        $require = (array) ($json['require'] ?? []);
        unset($require[self::MILLWRIGHT]);
        $require[self::EXTENSION_MANAGER] ??= self::requirement($target);
        $json['require'] = $require;

        return $json;
    }
}
