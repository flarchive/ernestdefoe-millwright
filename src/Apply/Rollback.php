<?php

namespace ErnestDefoe\Millwright\Apply;

use ErnestDefoe\Millwright\Host\Opcache;
use ErnestDefoe\Millwright\Plan\Change;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Undoes an apply by reading its journal backwards.
 *
 * It must work on a journal whose last entry is `begun` and not `done` —
 * that is the whole reason the journal is written before the act. That entry
 * describes a change that may have happened fully, partly, or not at all, and
 * the on-disk state is the only authority. So every step here is written to be
 * true whichever it was:
 *
 *   - restoring from the trash is skipped if the trash slot is empty
 *   - removing an added package is skipped if it is not there
 *   - a live directory is moved aside rather than deleted, even during a
 *     rollback, so a mistake here is still recoverable by hand
 *
 * Cost is proportional to the change, not the tree. Rolling back a
 * one-extension update moves one directory, which is why this works on a host
 * with a disk quota where copying vendor would not.
 */
class Rollback
{
    use VendorPaths;

    /**
     * @param ?string $installPath the forum root, when the manifests should be
     *        put back too. Optional so the recovery tests can exercise the
     *        filesystem half on a bare tree with no Composer project in it.
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $vendorDir,
        protected string $trashDir,
        protected Journal $journal,
        protected ?string $installPath = null,
        protected ?string $savedManifests = null,
    ) {
    }

    /**
     * @return list<string> what was undone, newest first
     */
    public function run(): array
    {
        /*
         * No early return on an empty journal.
         *
         * An empty journal means no FILES were moved. It does not mean nothing
         * changed: the plan phase runs Composer with --no-install, and Composer
         * rewrites composer.json and composer.lock the moment it succeeds —
         * before the journal has a single entry. A run that fails after that
         * point leaves the manifests describing a site that does not exist, and
         * returning early here left them that way while reporting that there
         * was nothing to undo.
         */
        $entries = $this->journal->entries();
        $undone = [];

        /*
         * Before the first move, as before a swap: once Millwright itself is put
         * back, a class this request has not met yet is the OTHER version's file.
         * 1.26.0's undo put 1.25.12 back, then reached for its own AutoloaderCopy,
         * which 1.25.12 does not have; it died before clearing the compiled code,
         * and no page booted for a minute (edonline, 2026-12-08).
         */
        foreach ($entries as $entry) {
            if (($entry['change']['package'] ?? null) === Swapper::OWN_PACKAGE) {
                SwapFinisher::preload();
                break;
            }
        }

        // Backwards: the last thing done is the first thing undone.
        foreach (array_reverse($entries) as $entry) {
            if (! isset($entry['change'])) {
                continue;
            }

            $change = Change::fromArray((array) $entry['change']);
            $trash = (string) ($entry['trash'] ?? $change->trashName());

            match ($change->op) {
                Change::REPLACE => $this->restore($change, $trash),
                Change::ADD => $this->uninstall($change),
                Change::REMOVE => $this->restore($change, $trash),
                default => throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.apply.unknown_change', ['op' => $change->op, 'package' => $change->package])),
            };

            $undone[] = $change->describe($this->translator);
        }

        foreach ($this->restoreManifests() as $line) {
            $undone[] = $line;
        }

        return $undone;
    }

    /**
     * Put composer.lock — and composer.json, if installing changed it — back.
     *
     * Without this a rollback is only half a rollback, and the half it leaves
     * out is the half that misleads. The plan phase runs `composer update
     * --no-install`, which rewrites the lock immediately; moving the files back
     * afterwards while leaving the lock claiming the new versions gives a site
     * whose record of itself is wrong. Nothing looks broken. The damage appears
     * at the NEXT update, when Composer diffs from a lock that says work was
     * done that was undone, and plans around packages it believes are already in
     * place.
     *
     * Copied rather than renamed, so a failure part-way leaves the saved copy
     * intact and this can simply be run again.
     *
     * @return list<string>
     */
    protected function restoreManifests(): array
    {
        if ($this->installPath === null || $this->savedManifests === null) {
            return [];
        }

        $done = [];

        foreach (['composer.lock', 'composer.json'] as $file) {
            $saved = $this->savedManifests.'/'.$file.'.before';

            if (! is_file($saved)) {
                // Saved by every resolve; absent only when the run stopped
                // before planning, so there is nothing of it to put back.
                continue;
            }

            if (! Tree::replaceFile($saved, $this->installPath.'/'.$file)) {
                throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.rollback.put_back_failed', ['file' => $file, 'from' => $saved]));
            }

            $done[] = $this->translator->trans('ernestdefoe-millwright.api.rollback.restored', ['file' => $file]);
        }

        return $done;
    }

    /** Put the stashed version back, discarding whatever is live. */
    protected function restore(Change $change, string $trashName): void
    {
        $live = $this->path($this->vendorDir, $change->relativePath());
        $stash = $this->path($this->trashDir, $trashName);

        // An earlier put-back copied the stash in across filesystems and was killed
        // deleting it: the live copy is the whole one, what is left of the stash is not.
        // A marker from the betas names no source, and they wrote one on forward copies
        // from staging too: it is the stash's copy only if what is left of the stash matches it.
        if (Tree::finishMove($stash, $live, fn (): bool => $this->holds($live, $stash))) {
            Opcache::forgetTree($live);

            return;
        }

        if (! is_dir($stash)) {
            /*
             * The interrupted case: the process died before the stash, so the
             * live copy is still the original and there is nothing to restore.
             * Doing nothing is correct — and touching the live directory here
             * would destroy the very thing being recovered.
             */
            return;
        }

        if (is_dir($live)) {
            // The new version. Moved aside, not deleted — see the class comment.
            $aside = $this->path($this->trashDir, $change->trashName().'.rolledback');
            Tree::delete($aside);

            if (! Tree::move($live, $aside)) {
                throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.rollback.move_aside_failed', ['path' => $live]));
            }
        }

        $this->ensureDir(dirname($live));

        if (! Tree::move($stash, $live)) {
            throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.rollback.restore_failed', ['from' => $stash, 'to' => $live]));
        }

        // The swap dropped the new version's compiled files; the put-back must drop them too.
        Opcache::forgetTree($live);
    }

    /** Whether every file left in $part is in $whole, the same. */
    protected function holds(string $whole, string $part): bool
    {
        if (! is_dir($part)) {
            return true;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($part, \FilesystemIterator::SKIP_DOTS)) as $item) {
            $there = $whole.substr($item->getPathname(), strlen($part));

            if ($item->isLink() ? @readlink($there) !== @readlink($item->getPathname()) : (! is_file($there) || md5_file($there) !== md5_file($item->getPathname()))) {
                return false;
            }
        }

        return true;
    }

    /** Take out a package this apply had added. */
    protected function uninstall(Change $change): void
    {
        $live = $this->path($this->vendorDir, $change->relativePath());

        if (! is_dir($live)) {
            // Never installed — the apply died before this step.
            return;
        }

        $aside = $this->path($this->trashDir, $change->trashName().'.rolledback');
        Tree::delete($aside);
        $this->ensureDir(dirname($aside));

        if (! Tree::move($live, $aside)) {
            throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.rollback.remove_failed', ['path' => $live]));
        }

        $this->tidyVendorDir(dirname($live));
    }
}
