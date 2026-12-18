<?php

namespace ErnestDefoe\Millwright\Plan;

use Composer\Semver\Semver;
use ErnestDefoe\Millwright\Config\StabilityRule;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Work\UpdateCheck;

/**
 * Which pinned requirements an update may raise, and to what.
 *
 * The whole feature exists because pressing Update on a pinned package did
 * nothing and said Finished. `composer update vendor/name` against
 * `"vendor/name": "2.1.1"` answers "Nothing to modify in lock file" and exits
 * 0 — the constraint forbids the move, and nothing anywhere says so.
 *
 * Because the answer edits composer.json, the rules live in one place and are
 * the same whoever is asking — the admin screen or the console:
 *
 *   - **The target comes from this site's own check**, never from the caller.
 *     A version supplied by a client would be an arbitrary string written
 *     straight into composer.json: a short walk to a downgrade, or to a package
 *     nobody chose.
 *   - **Only where the constraint keeps the update out.** An exact pin is
 *     raised to the new version. A range that leaves it out (`^2.5` when 3.1.0
 *     is offered, `^0.15.0` when 0.16.1 is) becomes `^<new version>`: without
 *     that, Update ran, moved nothing and the card still offered the update
 *     (Bento and AI Helper on dev, 2026-12-06). A range that already admits it
 *     is never touched.
 *   - **The site's own spelling is kept.** A forum that writes `v0.3.1` gets
 *     `v0.3.2`, not `0.3.2`: a constraint that changes shape reads as something
 *     nobody did on purpose.
 *
 * Asking is separate from allowing. This says what COULD be raised; the caller
 * still has to have been given permission — `repin: true` from the screen, or
 * `--repin` on the command line.
 */
class Repin
{
    public function __construct(
        protected string $composerJsonPath,
        protected UpdateCheck $updates,
    ) {
    }

    /**
     * The requirements standing in the way of updating these packages.
     *
     * @param list<string> $packages
     * @return array<string,array{from:string,to:string}> package => the
     *         requirement it has, and the one it would have to be raised to
     */
    public function pins(array $packages): array
    {
        $available = (array) $this->cachedUpdates();
        $rule = StabilityRule::fromComposerJson($this->composerJsonPath);
        $core = $this->installedCore();
        $out = [];

        $require = (array) ($this->readJson($this->composerJsonPath)['require'] ?? []);

        foreach ($packages as $package) {
            $constraint = $require[$package] ?? null;
            $to = $available[$package]['to'] ?? null;

            if (! is_string($constraint) || ! is_string($to)) {
                continue;
            }

            // A check saved before the rules held it, or under another core:
            // raising the requirement to it would only make the resolve fail.
            if (! $rule->allows($package, $to)
                || ! UpdateCheck::coreRuns($core, is_string($available[$package]['core'] ?? null) ? $available[$package]['core'] : null)) {
                continue;
            }

            $raised = self::raise($constraint, $to);

            if ($raised !== null) {
                $out[$package] = ['from' => $constraint, 'to' => $raised];
            }
        }

        return $out;
    }

    /**
     * The requirement a package must have before `composer update` can reach
     * `$to`, or null when the one it has already lets it (or nothing should
     * change it).
     *
     * An exact pin moves to the new version, in the site's own spelling. Only
     * a target NEWER than the pin: the check is saved when it runs, so straight
     * after moving to v1.21.3 it could still say "→ v1.21.3", and --repin
     * "raised" v1.21.3 to v1.21.3 and moved nothing (live box, 2026-10-13).
     *
     * A range that leaves the target out becomes `^<target>` (`~<target>` for a
     * tilde range). A branch
     * (`dev-main`), an alias and a constraint Composer cannot read are left
     * alone: nothing here can say what the admin meant by them.
     */
    public static function raise(string $constraint, string $to): ?string
    {
        $version = ltrim($to, 'v');

        if (PackageName::isExactPin($constraint)) {
            if (version_compare($version, ltrim($constraint, 'v'), '<=')) {
                return null;
            }

            return str_starts_with($constraint, 'v') && ! str_starts_with($to, 'v') ? 'v'.$to : $to;
        }

        if ($version === '' || str_contains($constraint, 'dev') || str_contains($constraint, ' as ')) {
            return null;
        }

        try {
            // A tilde range stays a tilde range: `~3.5.1` asked for patch releases only.
            return Semver::satisfies($version, $constraint) ? null : (str_starts_with(trim($constraint), '~') ? '~' : '^').$version;
        } catch (\UnexpectedValueException $e) {
            // Unreadable: Composer would refuse it too, so there is nothing to raise from.
            return null;
        }
    }

    /**
     * Which of these composer.json holds at an exact version, whether or not
     * the check knows of anything newer.
     *
     * A pinned package with no target is one an update CANNOT move: Composer
     * answers "Nothing to modify in lock file" and the run goes green. The
     * console asks this so it can re-check, or refuse, instead of starting it.
     *
     * @param list<string> $packages
     * @return array<string,string> package => its exact constraint
     */
    public function pinned(array $packages): array
    {
        $require = (array) ($this->readJson($this->composerJsonPath)['require'] ?? []);
        $out = [];

        foreach ($packages as $package) {
            $constraint = $require[$package] ?? null;

            if (is_string($constraint) && PackageName::isExactPin($constraint)) {
                $out[$package] = $constraint;
            }
        }

        return $out;
    }

    /**
     * The same answer as {@see pins()}, in the shape a run is recorded with.
     *
     * @param list<string> $packages
     * @return array<string,string>
     */
    public function targetsFor(array $packages): array
    {
        return array_map(fn (array $pin): string => $pin['to'], $this->pins($packages));
    }

    /** @return array<string,mixed> */
    protected function cachedUpdates(): array
    {
        return (array) ($this->updates->cached()['updates'] ?? []);
    }

    protected function installedCore(): ?string
    {
        $lock = $this->readJson(dirname($this->composerJsonPath).'/composer.lock');

        foreach ((array) ($lock['packages'] ?? []) as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'flarum/core') {
                return (string) ($package['version'] ?? '');
            }
        }

        return null;
    }

    /** @return array<string,mixed> */
    protected function readJson(string $path): array
    {
        return StateFile::read($path);
    }
}
