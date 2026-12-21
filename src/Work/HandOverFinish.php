<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Host\FlarumUpdater;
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
 *   - where they cannot, Flarum's own updater migrates in a fresh request
 *     (through the Extension Manager's early bootstrap, which honours the same
 *     one-time token), and the rest is done on disk: the changed extensions'
 *     public assets are copied, the cache store and Flarum's storage caches
 *     are emptied, and the bundle manifest is removed so the next request
 *     compiles every bundle on the new code (RevisionCompiler::getUrl).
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

        return $this->run->translator->trans('ernestdefoe-millwright.api.composer.hand_over_finished');
    }

    /**
     * "Your forum is working" only when it is: / and /api answering is not enough, because a stylesheet that
     * cannot be built on the new Flarum (an extension calling a method it removed) fails only when one is
     * compiled (dev, 2026-12-06: every asset compile failed while / still answered from the old bundles).
     * The forum page is asked for, which compiles its bundles on the new code, and the forum's and admin's
     * bundles must then be in the manifest.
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

        $manifest = StateFile::read($this->run->forum->container->make(Paths::class)->public.'/assets/rev-manifest.json');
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
        $this->migrateThroughUpdater();

        $paths = $run->forum->container->make(Paths::class);
        $this->publishChangedAssets($paths->public.'/assets/extensions');

        $run->forum->container->make(Cache::class)->flush();

        foreach (['formatter', 'locale', 'views'] as $dir) {
            array_map('unlink', glob($paths->storage.'/'.$dir.'/*') ?: []);
        }

        @unlink($paths->public.'/assets/rev-manifest.json');
    }

    protected function migrateThroughUpdater(): void
    {
        (new FlarumUpdater($this->run->translator, $this->http, $this->run->siteUrl, $this->run->storagePath))->migrate();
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
