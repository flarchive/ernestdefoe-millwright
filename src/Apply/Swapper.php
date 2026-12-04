<?php

namespace ErnestDefoe\Millwright\Apply;

use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Work\AutoloadFiles;
use Flarum\Locale\TranslatorInterface;

/**
 * Swaps every package of a plan in one go, picking up where an interrupted swap stopped.
 *
 * All in one step: between the first swap and the autoloader rebuild, vendor/ is
 * ahead of the class map, and that interval must never span two requests.
 */
class Swapper
{
    public const OWN_PACKAGE = 'ernestdefoe/millwright';

    /** The early bootstrap's own `autoload.files` entry, which must survive every swap. */
    public const OWN_BOOTSTRAP = self::OWN_PACKAGE.'/bootstrap/web-reset.php';

    /** Where that entry points while a swap replaces Millwright itself (bootstrap/early.php). */
    public const EARLY_COPY = '.millwright-early.php';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Applier $applier,
        protected Journal $journal,
        protected string $vendorDir,
    ) {
    }

    /**
     * Flarum core LAST: the request that swaps it is the one that brings the
     * database up to date.
     *
     * @param list<Change> $plan
     * @return list<Change>
     */
    public static function order(array $plan): array
    {
        usort($plan, fn (Change $a, Change $b) => (int) ($a->package === 'flarum/core') <=> (int) ($b->package === 'flarum/core'));

        return $plan;
    }

    /**
     * Safe to call again after an interruption: the change a kill left begun is
     * finished from what is on disk, and a package the journal records as done
     * is skipped (swapping it again would put the NEW version in the trash under
     * the old one's name).
     *
     * @param list<Change> $plan
     * @return array{swapped:int, prunedFiles:bool}
     */
    public function swapAll(array $plan): array
    {
        /*
         * Before anything moves. Composer requires `autoload.files` before the
         * early bootstrap runs, so an entry whose file a cut-off swap took away
         * would fail every request before the recovery could start.
         */
        try {
            $this->protectOwnBootstrap($plan);
            AutoloadFiles::withdraw(
                $this->vendorDir,
                array_map(fn (Change $c) => $c->relativePath(), $plan),
                rtrim($this->vendorDir, '/').'/'.self::OWN_BOOTSTRAP
            );
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->translator->trans('ernestdefoe-millwright.api.fs.write_failed', ['path' => $e->getMessage()]), 0, $e);
        }

        $this->applier->finishInterrupted();
        $done = $this->done();
        $swapped = 0;

        foreach (self::order($plan) as $change) {
            if (isset($done[$change->package])) {
                continue;
            }

            $this->applier->applyOne($change);
            $swapped++;
        }

        $pruned = AutoloadFiles::pruneMissing($this->vendorDir) !== [];
        $this->forgetCompiled($plan);

        return ['swapped' => $swapped, 'prunedFiles' => $pruned];
    }

    /**
     * A plan that moves Millwright's own package would leave its files entry
     * pointing into an absent folder between the two renames: point it at a copy
     * of bootstrap/early.php in vendor/ for the length of the swap.
     *
     * @param list<Change> $plan
     */
    public function protectOwnBootstrap(array $plan): void
    {
        if (array_filter($plan, fn (Change $c) => $c->package === self::OWN_PACKAGE) === []) {
            return;
        }

        $copy = rtrim($this->vendorDir, '/').'/'.self::EARLY_COPY;
        $template = dirname(__DIR__, 2).'/bootstrap/early.php';

        if (! @copy($template, $copy.'.tmp') || ! @rename($copy.'.tmp', $copy)) {
            @unlink($copy.'.tmp');

            throw new \RuntimeException($copy);
        }

        AutoloadFiles::redirect($this->vendorDir, self::OWN_BOOTSTRAP, self::EARLY_COPY);
    }

    /**
     * This process registers in-process right after the swap; opcache must not
     * hand it a swapped file's previous compiled version.
     *
     * @param list<Change> $plan
     */
    protected function forgetCompiled(array $plan): void
    {
        if (! function_exists('opcache_invalidate') || ! (bool) @ini_get('opcache.enable')) {
            return;
        }

        foreach ($plan as $change) {
            $dir = rtrim($this->vendorDir, '/').'/'.$change->relativePath();

            if (! is_dir($dir)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    @opcache_invalidate($file->getPathname(), true);
                }
            }
        }
    }

    /** @return array<string,true> the packages this run's journal records as swapped */
    protected function done(): array
    {
        $done = [];

        foreach ($this->journal->entries() as $entry) {
            $package = $entry['change']['package'] ?? null;

            if (($entry['state'] ?? null) === 'done' && is_string($package)) {
                $done[$package] = true;
            }
        }

        return $done;
    }
}
