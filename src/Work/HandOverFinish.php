<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Host\SiteHealth;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Plan\Change;
use Flarum\Extension\Extension;
use Flarum\Foundation\Paths;
use GuzzleHttp\ClientInterface;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Finishing a hand-over to Flarum's Extension Manager in the step that made
 * it, so it never depends on the admin page staying open.
 *
 * After the swap, finalise needed a fresh web request from the old Millwright
 * page (FreshCode) and nothing else could give it one: the Extension Manager's
 * own page only appears once finalise has rebuilt the assets. An admin who
 * closed the tab was left on the new Flarum with nothing to finish the run
 * (dev, 2026-12-06). So the work finalise would do is done here, in code that
 * is fresh by construction:
 *
 *   - where processes can be started, `php flarum migrate`, `assets:publish`
 *     and `cache:clear`, each a new process on the new code;
 *   - where they cannot, the changed extensions' migrations run here through
 *     Flarum's own migrator (the core bridge has migrated Flarum itself), and
 *     the rest is done on disk: the changed extensions'
 *     public assets are copied, the cache store and Flarum's storage caches
 *     are emptied, and the bundles' revisions are forgotten so the next
 *     request compiles every bundle on the new code (RevisionCompiler::getUrl).
 *
 * When it succeeds the run has nothing left to finalise (ComposerSteps), and
 * StepRunner ends it in the same call. When it fails, or the new Flarum's pages
 * cannot be built, it throws inside the core bridge, which puts everything
 * back: never "finished" over a broken forum.
 */
class HandOverFinish
{
    /** Beside the run: the hand-over was finished in its swap step. */
    public const MARKER = 'handed-over.json';

    /** Flarum 2's asset revisions (Flarum\Frontend\Compiler\DatabaseVersioner::TABLE). */
    protected const REVISIONS = 'asset_revisions';

    public function __construct(
        protected RunContext $run,
        protected ClientInterface $http,
    ) {
    }

    public static function done(string $workDir): bool
    {
        return is_file($workDir.'/'.self::MARKER);
    }

    /**
     * @return string the line for the run's log
     *
     * @throws \RuntimeException when the new Flarum cannot be finished here, or its pages cannot be built:
     *         called inside the core bridge (Finaliser::bridgeCore), which then puts everything back
     */
    public function finish(): string
    {
        $this->run->composer->processes() ? $this->inProcesses() : $this->onDisk();
        $this->assertFrontendBuilds();
        $this->endSwap();
        StateFile::write($this->run->workDir.'/'.self::MARKER, ['finished' => time()]);
        $this->recordCoreForUndo();

        return $this->run->translator->trans('ernestdefoe-millwright.api.composer.hand_over_finished');
    }

    /**
     * "Your forum is working" only when it is: / and /api answering is not enough, because a stylesheet that
     * cannot be built on the new Flarum (an extension calling a method it removed) fails only when one is
     * compiled (dev, 2026-12-06: every asset compile failed while / still answered from the old bundles).
     * The forum page is asked for, which compiles its bundles on the new code, and the forum's and admin's
     * bundles must then have a revision.
     */
    protected function assertFrontendBuilds(): void
    {
        $t = $this->run->translator;

        if ($this->run->siteUrl !== '') {
            $answer = (new SiteHealth($t, $this->http, $this->run->siteUrl))->check();

            if (! $answer['ok']) {
                throw new \RuntimeException($t->trans('ernestdefoe-millwright.api.composer.hand_over_site_broken', ['why' => $answer['why']]));
            }
        }

        $manifest = $this->revisions();
        $bundles = $this->run->composer->processes() ? ['forum.js', 'forum.css', 'admin.js', 'admin.css'] : ['forum.js', 'forum.css'];
        $missing = array_values(array_filter($bundles, fn (string $b) => empty($manifest[$b])));

        if ($missing !== []) {
            throw new \RuntimeException($t->trans('ernestdefoe-millwright.api.composer.hand_over_assets_broken', ['bundles' => implode(', ', $missing)]));
        }
    }

    protected function inProcesses(): void
    {
        $command = new FlarumCommand($this->run->translator, $this->run->installPath, $this->run->composer, $this->run->forum->container);

        foreach (['migrate', 'assets:publish', 'cache:clear'] as $name) {
            $result = $command->run($name);

            if ($result['code'] !== 0) {
                throw new \RuntimeException("`flarum $name` failed: ".FlarumCommand::excerpt($result['output']));
            }
        }
    }

    protected function onDisk(): void
    {
        $run = $this->run;
        $this->migrateChangedExtensions();

        $paths = $run->forum->container->make(Paths::class);
        $this->publishChangedAssets($paths->public.'/assets/extensions');

        $run->forum->container->make(Cache::class)->flush();

        foreach (['formatter', 'locale', 'views'] as $dir) {
            array_map('unlink', glob($paths->storage.'/'.$dir.'/*') ?: []);
        }

        $this->forgetRevisions($paths->public.'/assets/rev-manifest.json');
    }

    /**
     * The compiled bundles' revisions. Flarum 2 keeps them in a table
     * (DatabaseVersioner, every 2.x release) and never writes rev-manifest.json,
     * so reading the file failed every hand-over on a forum that hadn't kept
     * one from 1.x.
     *
     * @return array<string,string>
     */
    protected function revisions(): array
    {
        return $this->run->forum->db->table(self::REVISIONS)->pluck('revision', 'file')->all();
    }

    /** With no revision recorded, the next request compiles every bundle on the new code (RevisionCompiler::getUrl). */
    protected function forgetRevisions(string $manifest): void
    {
        $this->run->forum->db->table(self::REVISIONS)->delete();
        @unlink($manifest);
    }

    /**
     * The migrations of the extensions this run moved that are now enabled:
     * the Extension Manager's above all, enabled only after the core bridge
     * migrated. Flarum's updater can't run them: it answers only while the
     * database records an older Flarum than the files, which the bridge has
     * just put right, and which a hand-over on Flarum 2.1 never changes. Asking
     * it again was a 405 on every host without proc_open (2026-12-23). So they
     * run here, from the new files, through Flarum's own migrator.
     */
    protected function migrateChangedExtensions(): void
    {
        $forum = $this->run->forum;
        $enabled = json_decode((string) $forum->db->table('settings')->where('key', 'extensions_enabled')->value('value'), true);

        foreach ($this->run->plan() as $change) {
            $dir = $this->run->vendor().'/'.$change->package;
            $json = StateFile::read($dir.'/composer.json');

            if ($change->op === Change::REMOVE || ($json['type'] ?? null) !== 'flarum-extension') {
                continue;
            }

            $extension = new Extension($dir, $json);

            if (in_array($extension->getId(), is_array($enabled) ? $enabled : [], true) && $extension->hasMigrations()) {
                $forum->extensions->migrate($extension);
            }
        }
    }

    /** What `assets:publish` copies, for the packages this update changed: each one's own `assets/` folder. */
    protected function publishChangedAssets(string $target): void
    {
        foreach ($this->run->plan() as $change) {
            $source = $this->run->vendor().'/'.$change->package.'/assets';

            if ($change->op !== Change::REMOVE && is_dir($source)) {
                self::copyTree($source, $target.'/'.Extension::nameToId($change->package));
            }
        }
    }

    public static function copyTree(string $from, string $to): void
    {
        @mkdir($to, 0775, true);

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
            $dest = $to.'/'.substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? @mkdir($dest, 0775, true) : copy($item->getPathname(), $dest);
        }
    }

    /**
     * The Flarum version this run finished on, where the Extension Manager
     * looks for it: it offers Undo only for a run whose record names the Flarum
     * that is installed (RunStore::undoable(), `<run>.json.core`), and Millwright
     * never wrote one, so a hand-over could not be undone at all (2026-12-23).
     * The same `pretty_version#reference` it reads from installed.php.
     */
    protected function recordCoreForUndo(): void
    {
        $php = (string) @file_get_contents($this->run->vendor().'/composer/installed.php');

        if ($this->run->storagePath === ''
            || ! preg_match("/'flarum\\/core'\\s*=>\\s*array\\s*\\(([^()]*)/", $php, $core)
            || ! preg_match("/'pretty_version'\\s*=>\\s*'([^']+)'/", $core[1], $version)) {
            return;
        }

        $record = $version[1].(preg_match("/'reference'\\s*=>\\s*'([^']+)'/", $core[1], $reference) ? '#'.$reference[1] : '');
        @file_put_contents(StorageDir::of($this->run->storagePath).'/runs/'.$this->run->runId().'.json.core', $record);
    }

    /**
     * What finalise's register item does last. The vendor marker is ended by
     * SwapFinisher::reopen() right after this, once stale compiled code is dropped.
     */
    protected function endSwap(): void
    {
        if ($this->run->storagePath !== '') {
            @unlink(StorageDir::of($this->run->storagePath).'/swapping.json');
        }
    }
}
