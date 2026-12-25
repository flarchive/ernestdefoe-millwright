<?php

namespace ErnestDefoe\Millwright\Plan;

use Composer\Semver\Semver;
use ErnestDefoe\Millwright\Discover\Compatibility;

/**
 * What updating Flarum itself would do to the extensions already installed.
 *
 * This is the whole reason updating core is treated differently from
 * updating anything else. An extension update that fails is one extension; a
 * core update that fails is the forum. And the failure is not hypothetical —
 * Composer will simply refuse to resolve, at the end of a long wait, with a
 * wall of constraint text naming packages rather than extensions. Somebody then
 * has to work out which of their thirty extensions is the problem.
 *
 * So the question is asked BEFORE anything is pressed, and answered per
 * extension, by name.
 *
 * The cheap answer first, and usually it is the only one needed. Whether the
 * version you ALREADY have supports the target core is written in composer.lock
 * — no network, no Composer, exact. Only extensions that fail that test cost an
 * HTTP call to ask whether a newer release would fix it. On a forum where most
 * extensions are already current, this is nearly free.
 */
class CoreUpgrade
{
    /** The installed release already declares support. Nothing to do. */
    public const READY = 'ready';

    /** A newer release of this extension declares support; it comes along. */
    public const NEEDS_UPDATE = 'needs-update';

    /** Nothing published declares support. This is what would stop the upgrade. */
    public const BLOCKED = 'blocked';

    /** Not on Packagist, or installed from a local path. Unknowable from here. */
    public const UNKNOWN = 'unknown';

    /**
     * Handed back to be asked about later, not asked about now. One
     * HTTP call per extension inside this loop is what made the first
     * version take 28 seconds on a real forum.
     *
     * @param list<array<string,mixed>> $lockPackages composer.lock's packages
     * @param string $target the core version being considered, e.g. 2.1.0
     * @param array<string,string> $conflict that core's `conflict`, package => constraint
     * @return array{target:string, verdicts:list<array<string,mixed>>, pending:list<string>, blocked:int, updating:int}
     */
    public function preflight(array $lockPackages, string $target, array $conflict = []): array
    {
        $compat = new Compatibility($target);
        $refused = self::conflicting($lockPackages, $conflict);
        $verdicts = [];
        $ask = [];

        foreach ($lockPackages as $package) {
            if (($package['type'] ?? '') !== 'flarum-extension') {
                continue;
            }

            $name = (string) ($package['name'] ?? '');
            $installed = (string) ($package['version'] ?? '');
            $constraint = $package['require']['flarum/core'] ?? null;

            // The new core refuses this version whatever its own require says: a newer release has to come along.
            if (is_string($constraint) && $compat->admitsCore($constraint) && ! isset($refused[$name])) {
                $verdicts[$name] = [
                    'package' => $name,
                    'installed' => $installed,
                    'state' => self::READY,
                    'requires' => $constraint,
                    'to' => null,
                ];
                continue;
            }

            $ask[] = $name;
            $verdicts[$name] = [
                'package' => $name,
                'installed' => $installed,
                'state' => self::UNKNOWN,
                'requires' => is_string($constraint) ? $constraint : null,
                'to' => null,
                'conflict' => $refused[$name] ?? null,
            ];
        }

        $rows = $this->worstFirst(array_values($verdicts));

        return [
            'target' => $target,
            'verdicts' => $rows,
            'pending' => $ask,
            'blocked' => count(array_filter($rows, fn ($r) => $r['state'] === self::BLOCKED)),
            'updating' => count(array_filter($rows, fn ($r) => $r['state'] === self::NEEDS_UPDATE)),
        ];
    }

    /**
     * The flarum/core version in these lock entries, '' when there is none.
     *
     * @param list<array<string,mixed>> $lockPackages
     */
    public static function installedCore(array $lockPackages): string
    {
        foreach ($lockPackages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'flarum/core') {
                return (string) ($package['version'] ?? '');
            }
        }

        return '';
    }

    /**
     * The installed extensions and language packs Flarum ships with its core
     * (flarum/tags, flarum/messages, flarum/lang-english…), released in step
     * with it: what an update to a new Flarum minor has to take along.
     *
     * Most forums require them as `*`, which no core update moves: Composer
     * updates only the packages named and what they depend on, and these
     * depend on core, not the other way round. The 2.1.0-beta.5 rehearsal
     * (2026-12-18) handed over with core on 2.1 and all seventeen still on
     * 2.0.x, flarum/messages among them, so FoF's 2.1 releases were refused.
     *
     * Told apart from flarum/* libraries (font-awesome, json-api-server) by
     * their type, and from the Extension Manager, which the hand-over moves.
     * Not every flarum/* extension is released with core (flarum/ideation is
     * not; nor are language packs outside the monorepo): given the check's
     * $releasedWith, the packages with a release at exactly the target, only
     * those are taken (without it, every candidate: the start refuses a new
     * minor before that, see StartController::coreUpdate).
     *
     * @param list<array<string,mixed>> $lockPackages
     * @param list<string>|null $releasedWith
     * @return list<string>
     */
    public static function bundled(array $lockPackages, ?array $releasedWith = null): array
    {
        $line = self::minorLine(self::installedCore($lockPackages));
        $found = [];

        foreach ($lockPackages as $package) {
            $name = (string) ($package['name'] ?? '');

            if (! str_starts_with($name, 'flarum/') || in_array($name, ['flarum/core', HandOver::EXTENSION_MANAGER], true)
                || ! in_array($package['type'] ?? null, ['flarum-extension', 'flarum-locale'], true)
                || ($line !== '' && self::minorLine((string) ($package['version'] ?? '')) !== $line)
                || ($releasedWith !== null && ! in_array($name, $releasedWith, true))) {
                continue;
            }

            $found[] = $name;
        }

        return $found;
    }

    /**
     * The packages among $lists with a release at exactly $version, flarum/core left out: the ones
     * released with that Flarum, since flarum/framework's splits are tagged in step with core.
     *
     * @param array<string,list<string>> $lists package => its versions
     * @return list<string>
     */
    public static function releasedAt(array $lists, string $version): array
    {
        $want = ltrim($version, 'vV');
        $out = [];

        foreach ($lists as $name => $versions) {
            if ($name !== 'flarum/core' && in_array($want, array_map(fn ($v) => ltrim((string) $v, 'vV'), $versions), true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** "2.0" for v2.0.2 or 2.0.0-beta.1; '' when it is not a version. */
    public static function minorLine(string $version): string
    {
        return preg_match('/^v?(\d+)\.(\d+)\./', $version, $m) ? $m[1].'.'.$m[2] : '';
    }

    /**
     * The installed packages a core's `conflict` refuses, package => the
     * conflicting constraint. Matched on the installed version, as Composer does.
     *
     * @param list<array<string,mixed>> $lockPackages
     * @param array<string,string> $conflict
     * @return array<string,string>
     */
    public static function conflicting(array $lockPackages, array $conflict): array
    {
        $found = [];

        foreach ($lockPackages as $package) {
            $name = (string) ($package['name'] ?? '');
            $constraint = $conflict[$name] ?? null;

            if (! is_string($constraint)) {
                continue;
            }

            try {
                if (Semver::satisfies((string) ($package['version'] ?? ''), $constraint)) {
                    $found[$name] = $constraint;
                }
            } catch (\UnexpectedValueException) {
                // Unreadable here: asked about rather than called ready, and the resolve still applies it.
                $found[$name] = $constraint;
            }
        }

        return $found;
    }

    /**
     * Blocked first, then needs-update, then the rest — and applied again by
     * the screen as each batch of verdicts arrives (CorePanel.applyVerdicts),
     * not only when the rows are built.
     *
     * The list exists to answer "what stops me", and burying two blockers among
     * thirty ready rows is the same as not answering. Sorting only in
     * preflight() looked right and was useless: at that point everything
     * unresolved is equally unknown, so the rows were alphabetical, and the
     * blockers stayed buried at the exact moment they became known.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    protected function worstFirst(array $rows): array
    {
        $order = [self::BLOCKED => 0, self::UNKNOWN => 1, self::NEEDS_UPDATE => 2, self::READY => 3];

        usort($rows, function (array $a, array $b) use ($order) {
            $byState = ($order[$a['state']] ?? 9) <=> ($order[$b['state']] ?? 9);

            return $byState !== 0 ? $byState : strcasecmp($a['package'], $b['package']);
        });

        return $rows;
    }
}
