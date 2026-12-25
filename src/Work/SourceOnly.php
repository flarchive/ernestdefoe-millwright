<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Plan\LockDiff;
use ErnestDefoe\Millwright\Plan\SourceArchive;
use ErnestDefoe\Millwright\Run\NotYet;
use ErnestDefoe\Millwright\Run\StoppedBeforeChange;

/**
 * Packages with only a git source: a download address for each, worked out
 * from it and asked before anything moves; see SourceArchive. Without this,
 * such a package was planned, never fetched, and failed in apply with
 * "Nothing staged", putting the whole run back.
 *
 * Asked in a plan step of its own, after the plan is written, and
 * checkpointed: each answer is kept in archives.json as it comes, a request
 * asks for at most BUDGET seconds and then lets the next one go on, and a
 * package whose asking was cut off ATTEMPTS times counts as having no
 * download. Asked inside the resolve, a request the host cut off while it
 * waited for a forge started the resolve over, every time.
 *
 * A package with no download, or from a path repository, stops the plan,
 * named, with the way out, and with the manifests put back: nothing has been
 * downloaded or moved, so there is nothing to undo.
 */
class SourceOnly
{
    /** The plan step; see ComposerSteps::itemsFor(). */
    public const STEP = 'find downloads at git hosts';

    protected const BUDGET = 15;

    protected const ATTEMPTS = 3;

    public function __construct(
        protected RunContext $run,
        protected Fetcher $fetcher,
        /** @var \Closure(): void puts composer.json and the lock back as they were */
        protected \Closure $putBack,
    ) {
    }

    /**
     * What plan.json holds: the changes with files, the metapackages (metadata
     * only: Composer puts no files in vendor/ for them, so neither does a
     * swap), the downloads the lock names, and the packages still to ask about.
     *
     * @param list<Change> $changes
     * @param array<string,mixed> $after
     * @return array<string,mixed>
     */
    public static function plan(LockDiff $diff, array $changes, array $after): array
    {
        $metapackages = $diff->metapackages($after);
        $files = array_values(array_filter($changes, fn (Change $c) => ! in_array($c->package, $metapackages, true)));

        return [
            'changes' => array_map(fn (Change $c) => $c->toArray(), $files),
            'metadataOnly' => array_map(fn (Change $c) => $c->toArray(), array_values(array_filter($changes, fn (Change $c) => in_array($c->package, $metapackages, true)))),
            'sources' => $diff->sources($after),
            'fromSource' => array_map(
                fn (array $package) => ['source' => (array) ($package['source'] ?? []), 'path' => LockDiff::isPath($package)],
                $diff->withoutArchive($files, $after)
            ),
        ];
    }

    public function find(): ?string
    {
        $t = $this->run->translator;
        $plan = $this->run->planFile();
        $pending = (array) ($plan['fromSource'] ?? []);

        if ($pending === []) {
            return null;
        }

        $path = $this->run->workDir.'/archives.json';
        $found = is_file($path) ? RunContext::readJson($path) : [];
        $deadline = microtime(true) + $this->budget();
        $asked = 0;

        foreach ($pending as $name => $package) {
            if (isset($found[$name]['url']) || ($found[$name]['done'] ?? false)) {
                continue;
            }

            // At least one a request, or a short limit would never get anywhere.
            if ($asked > 0 && microtime(true) + 2 * Fetcher::PROBE_SECONDS > $deadline) {
                throw new NotYet($t->trans('ernestdefoe-millwright.api.composer.archives_continuing', ['done' => count(array_filter($found, fn ($f) => ! empty($f['done']))), 'count' => count($pending)]));
            }

            $attempts = (int) ($found[$name]['attempts'] ?? 0) + 1;
            $found[$name] = ['attempts' => $attempts, 'done' => false];
            StateFile::writeOrFail($path, $found, $t);

            $url = $package['path'] || $attempts > self::ATTEMPTS ? null : $this->fetcher->archiveFor((array) $package['source']);
            $found[$name] = ['attempts' => $attempts, 'done' => true, 'url' => $url];
            StateFile::writeOrFail($path, $found, $t);
            $asked++;
        }

        $none = [];
        $paths = [];

        foreach ($pending as $name => $package) {
            $url = $found[$name]['url'] ?? null;

            if ($url !== null) {
                $plan['sources'][$name] = ['url' => $url, 'type' => 'zip', 'reference' => SourceArchive::commit((array) $package['source']), 'shasum' => null, 'from' => 'source'];
            } elseif ($package['path']) {
                $paths[] = $name;
            } else {
                $none[] = $name;
            }
        }

        if ($none !== [] || $paths !== []) {
            ($this->putBack)();

            throw new StoppedBeforeChange($this->refusal($none, $paths));
        }

        StateFile::writeOrFail($this->run->workDir.'/plan.json', $plan, $t);

        return $t->trans('ernestdefoe-millwright.api.composer.archives_found', ['count' => count($pending), 'packages' => implode(', ', array_keys($pending))]);
    }

    protected function budget(): float
    {
        return self::BUDGET;
    }

    /**
     * Why, then the way out: the Composer commands for what was asked for,
     * not for a dependency the restored manifests may not even name, with any
     * requirement this run was allowed to raise. Each command on a line of
     * its own, because the error box does not wrap.
     *
     * @param list<string> $none
     * @param list<string> $paths
     */
    protected function refusal(array $none, array $paths): string
    {
        $t = $this->run->translator;
        $why = implode(' ', array_filter([
            $none === [] ? null : $t->trans('ernestdefoe-millwright.api.composer.no_archive_at_source', ['packages' => implode(', ', $none), 'count' => count($none)]),
            $paths === [] ? null : $t->trans('ernestdefoe-millwright.api.composer.no_archive_path', ['packages' => implode(', ', $paths), 'count' => count($paths)]),
            $t->trans('ernestdefoe-millwright.api.composer.no_archive_way_out'),
        ]));

        return wordwrap($why, 80)."\n\n".implode("\n", self::wayOut($this->run->mode, $this->run->requested, $this->run->repin));
    }

    /**
     * @param list<string> $requested
     * @param array<string,string> $repin
     * @return list<string>
     */
    public static function wayOut(string $mode, array $requested, array $repin = []): array
    {
        $names = implode(' ', $requested);

        if ($mode === 'install') {
            return ["composer require $names"];
        }

        if ($mode === 'remove') {
            return ["composer remove $names"];
        }

        $lines = [];

        if ($repin !== []) {
            $pins = array_map(fn (string $package, string $version) => '"'.$package.':'.$version.'"', array_keys($repin), $repin);
            $lines[] = 'composer require --no-update '.implode(' ', $pins);
        }

        $lines[] = "composer update $names --with-dependencies";

        return $lines;
    }
}
