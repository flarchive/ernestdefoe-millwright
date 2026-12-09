<?php

namespace ErnestDefoe\Millwright\Apply;

use ErnestDefoe\Millwright\Plan\Change;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Puts a plan into the vendor tree, one package at a time, writing down each
 * step before it takes it.
 *
 * Two renames, never a delete.
 *
 *     vendor/<pkg>   → trash/<pkg>@<version>     (the old one is kept)
 *     staging/<pkg>  → vendor/<pkg>              (the new one arrives)
 *
 * Both are `rename()` (Tree::move), so each is atomic and effectively instantaneous. The
 * package is absent between them, and only between them: microseconds, for one
 * package, where deleting a tree and moving another in takes far longer.
 * Nothing is deleted at all during an apply: the old tree waits in the
 * trash until somebody prunes it, which is what makes rollback possible long
 * after the fact.
 *
 * POSIX cannot swap two directories atomically, so two renames is the floor. It
 * is not worth reaching for something cleverer.
 *
 * The applier does not resolve, download, or decide anything. It is handed a
 * list and a staging directory, and its only job is to be interruptible.
 */
class Applier
{
    use VendorPaths;

    /**
     * @param ?callable $observer Called after each filesystem step with a label
     *        and the change. Serves two purposes, which is why it earns its
     *        place in production code: the step driver reports progress through
     *        it, and the crash tests kill the process from it, which is the only
     *        way to prove the journal survives an interruption at each point
     *        rather than at a convenient one.
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $vendorDir,
        protected string $stagingDir,
        protected string $trashDir,
        protected Journal $journal,
        protected $observer = null,
    ) {
    }

    protected function observe(string $label, Change $change): void
    {
        if ($this->observer !== null) {
            ($this->observer)($label, $change);
        }
    }

    /**
     * One package, journalled.
     *
     * No "did the last run finish" guard here. The step driver does the
     * sequencing, and to it an unfinished journal is the NORMAL state: the
     * record of the run currently in progress. Refusing on it would make the
     * second step of every update fail.
     */
    public function applyOne(Change $change): string
    {
        $this->refusePathInstall($change);

        $this->ensureDir($this->trashDir);

        $seq = $this->journal->begin([
            'change' => $change->toArray(),
            'trash' => $change->trashName(),
        ]);

        $this->observe('journalled', $change);

        match ($change->op) {
            Change::REPLACE => $this->replace($change),
            Change::ADD => $this->add($change),
            Change::REMOVE => $this->remove($change),
            default => throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.apply.unknown_change', ['op' => $change->op, 'package' => $change->package])),
        };

        $this->journal->complete($seq);
        $this->observe('completed', $change);

        return $change->describe($this->translator);
    }

    /**
     * Finish the change a killed process left begun but not recorded as done,
     * by looking at the disk rather than trusting the record.
     *
     * Applying it again from the top is wrong in exactly one state: the new
     * version already in place, the journal not yet told. Its stash would move
     * the NEW version into the trash over the old one's copy, and the install
     * would then find nothing staged, so the swap could neither finish nor be
     * undone cleanly. Rollback never met this (it only goes backwards); finishing
     * a stopped swap forwards (Run\Unfinished) does.
     *
     *     staged copy still there  → stash the old one if it is still live, then install
     *     staged copy gone         → it was installed; only the record is missing
     */
    public function finishInterrupted(): void
    {
        foreach ($this->journal->interrupted() as $entry) {
            $change = Change::fromArray((array) ($entry['change'] ?? []));

            if ($change->op === Change::REMOVE) {
                $this->stash($change);
                $this->tidyVendorDir(dirname($this->path($this->vendorDir, $change->relativePath())));
            } elseif (is_dir($this->path($this->stagingDir, $change->relativePath()))) {
                if ($change->op === Change::REPLACE) {
                    $this->stash($change);
                }
                $this->install($change);
            }

            $this->journal->complete((int) $entry['seq']);
            $this->observe('completed', $change);
        }
    }

    /**
     * A package installed as a symlink belongs to somebody else.
     *
     * Composer installs a path repository by linking vendor/<pkg> at a checkout
     * on disk — the way every extension developer runs their own work, and the
     * way this forum is set up. Replacing one would move that link to the trash
     * and put a downloaded copy where it stood: the developer's forum quietly
     * stops using the tree they are editing, and nothing on screen says so.
     *
     * Refused BEFORE the journal is opened, so a refusal leaves no half-record
     * to reason about later. The message names the situation rather than the
     * symptom, because "could not move" would send somebody hunting for a
     * permissions problem that does not exist.
     */
    protected function refusePathInstall(Change $change): void
    {
        $live = $this->path($this->vendorDir, $change->relativePath());

        if (is_link($live)) {
            throw new RuntimeException(
                $this->translator->trans('ernestdefoe-millwright.api.apply.local_path', ['package' => $change->package, 'path' => 'vendor/'.$change->relativePath()])
            );
        }
    }

    protected function replace(Change $change): void
    {
        $this->stash($change);
        $this->observe('stashed', $change);

        $this->install($change);
        $this->observe('installed', $change);
    }

    protected function add(Change $change): void
    {
        $this->install($change);
        $this->observe('installed', $change);
    }

    protected function remove(Change $change): void
    {
        $this->stash($change);
        $this->observe('stashed', $change);

        /*
         * Only on a REMOVE. A REPLACE stashes and then installs into the same
         * parent, so tidying between the two would delete a directory that is
         * about to be recreated.
         */
        $this->tidyVendorDir(dirname($this->path($this->vendorDir, $change->relativePath())));
    }

    /** Move the installed version aside. Kept, never deleted. */
    protected function stash(Change $change): void
    {
        $live = $this->path($this->vendorDir, $change->relativePath());

        if (! is_dir($live)) {
            /*
             * Already absent. Not an error: a resumed apply reaches here after
             * the stash it is repeating already happened, and a plan built
             * against a slightly stale tree can name a package somebody removed
             * by hand. Either way there is nothing to preserve.
             */
            return;
        }

        $target = $this->path($this->trashDir, $change->trashName());

        // A copy-move killed mid-delete: the stash is whole, finish it.
        if (Tree::finishMove($live, $target)) {
            return;
        }

        if (is_dir($target)) {
            // Left by an earlier attempt at this same change. The live copy is
            // the newer truth, so the stale stash goes.
            Tree::delete($target);
        }

        $this->ensureDir(dirname($target));

        if (! Tree::move($live, $target)) {
            throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.apply.move_aside_failed', ['from' => $live, 'to' => $target]));
        }
    }

    /** Move the staged version into place. */
    protected function install(Change $change): void
    {
        $staged = $this->path($this->stagingDir, $change->relativePath());

        if (! is_dir($staged)) {
            throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.apply.nothing_staged', ['package' => $change->package, 'path' => $staged]));
        }

        $live = $this->path($this->vendorDir, $change->relativePath());

        if (is_dir($live)) {
            /*
             * Only reachable on an ADD whose package already exists, or a resumed
             * REPLACE whose stash succeeded and whose install is being repeated.
             * Moving it aside rather than deleting keeps the no-deletes rule
             * intact even on the paths nobody expects to hit.
             */
            $orphan = $this->path($this->trashDir, $change->trashName().'.superseded');
            Tree::delete($orphan);
            Tree::move($live, $orphan);
        }

        $this->ensureDir(dirname($live));

        if (! Tree::move($staged, $live)) {
            throw new RuntimeException($this->translator->trans('ernestdefoe-millwright.api.apply.move_in_failed', ['from' => $staged, 'to' => $live]));
        }
    }
}
