<?php

namespace ErnestDefoe\Millwright\Plan;

use Composer\Semver\Comparator;
use Composer\Semver\Constraint\Constraint;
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
     * Whether Flarum at $target should hand over: Flarum 2.1 or newer (its
     * pre-releases too), Millwright installed, and the Extension Manager either
     * missing or older than 2.1. Flarum 2.0's own Extension Manager is a
     * different package under the same name: a forum that had it beside
     * Millwright still has to be handed over, or "Update Flarum" moves Flarum
     * and leaves both behind (Claudius, discuss.flarum.org d/40745).
     *
     * $target is the version an update moves Flarum to, or the installed one
     * for a forum that is already on 2.1.
     *
     * @param list<array<string,mixed>> $lockPackages composer.lock's packages
     */
    public static function due(array $lockPackages, string $target): bool
    {
        if (! self::isNew($target)) {
            return false;
        }

        $versions = array_column($lockPackages, 'version', 'name');

        if (! array_key_exists(self::MILLWRIGHT, $versions)) {
            return false;
        }

        $manager = $versions[self::EXTENSION_MANAGER] ?? null;

        return $manager === null || self::isOld((string) $manager);
    }

    /**
     * The installed Flarum when this forum is due a hand-over on its own (it is
     * already on 2.1 or newer with Millwright still here), or null.
     *
     * @param list<array<string,mixed>> $lockPackages composer.lock's packages
     */
    public static function dueNow(array $lockPackages): ?string
    {
        $installed = CoreUpgrade::installedCore($lockPackages);

        return self::due($lockPackages, $installed) ? $installed : null;
    }

    /** Flarum 2.1 or newer, its pre-releases and dev branches included. */
    protected static function isNew(string $version): bool
    {
        try {
            return Comparator::greaterThanOrEqualTo((new VersionParser())->normalize($version), '2.1.0.0-dev');
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /** An Extension Manager older than 2.1. A version that can't be read (`dev-main`) isn't counted as old. */
    protected static function isOld(string $version): bool
    {
        try {
            $normalized = (new VersionParser())->normalize($version);
        } catch (\UnexpectedValueException) {
            return false;
        }

        // A named branch sorts below every release, which says nothing about which one it is.
        return ! str_starts_with($normalized, 'dev-') && Comparator::lessThan($normalized, '2.1.0.0-dev');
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
     * A requirement already there is kept when it admits $target (`*`, `^2.0`),
     * and raised when it can't (an exact `2.0.1` or `~2.0.0` from Flarum 2.0's
     * own Extension Manager would fail the resolve). A pre-release target is
     * always written out: only its own constraint lets Composer pick a beta.
     *
     * @param array<string,mixed> $json
     * @return array<string,mixed>
     */
    public static function edit(array $json, string $target): array
    {
        $require = (array) ($json['require'] ?? []);
        unset($require[self::MILLWRIGHT]);

        $existing = $require[self::EXTENSION_MANAGER] ?? null;

        if (! is_string($existing) || ! self::admits($existing, $target)) {
            $require[self::EXTENSION_MANAGER] = self::requirement($target);
        }

        $json['require'] = $require;

        return $json;
    }

    protected static function admits(string $constraint, string $target): bool
    {
        $target = ltrim($target, 'vV');

        if (VersionParser::parseStability($target) !== 'stable') {
            return false;
        }

        try {
            $parser = new VersionParser();

            return $parser->parseConstraints($constraint)->matches(new Constraint('==', $parser->normalize($target)));
        } catch (\UnexpectedValueException) {
            return false;
        }
    }
}
