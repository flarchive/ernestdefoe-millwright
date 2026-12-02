<?php

namespace ErnestDefoe\Millwright\Apply;

use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Work\AutoloadFiles;
use Flarum\Locale\TranslatorInterface;

/**
 * Swaps every package of a plan in one go, picking up where an interrupted swap stopped.
 *
 * All of them in one step, not one per step. Each swap is two renames, so fifty
 * take milliseconds; what took minutes was everything a step does around them.
 * One package per step left vendor/ part new and part old, behind an autoloader
 * that knew neither, for as long as the steps took: two minutes and 213 errors
 * on edonline (2026-12-02), and for ever on a host whose next step could not
 * boot through the half-swapped extensions (SpikeNit, d/83).
 *
 * Needs no Flarum, so Run\Unfinished can finish a swap at the start of a request.
 */
class Swapper
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Applier $applier,
        protected Journal $journal,
        protected string $vendorDir,
    ) {
    }

    /**
     * Flarum core LAST: the request that swaps it is the one that brings the
     * database up to date (Finaliser::bridgeCore).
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
     * finished from what is on disk (Applier::finishInterrupted), and a package
     * the journal records as done is skipped (swapping it again would put the NEW
     * version in the trash under the old one's name).
     *
     * @param list<Change> $plan
     * @return array{swapped:int, prunedFiles:bool}
     */
    public function swapAll(array $plan): array
    {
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

        /*
         * Once, after all of them. A package with `autoload.files` that this swap
         * took away would otherwise kill every request inside Composer's
         * autoloader, the next step and its undo included. See AutoloadFiles.
         */
        $pruned = AutoloadFiles::pruneMissing($this->vendorDir) !== [];

        return ['swapped' => $swapped, 'prunedFiles' => $pruned];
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
