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
    /** The early bootstrap's own `autoload.files` entry, which must survive every swap. */
    public const OWN_BOOTSTRAP = 'ernestdefoe/millwright/bootstrap/web-reset.php';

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
        AutoloadFiles::withdraw(
            $this->vendorDir,
            array_map(fn (Change $c) => $c->relativePath(), $plan),
            rtrim($this->vendorDir, '/').'/'.self::OWN_BOOTSTRAP
        );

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
