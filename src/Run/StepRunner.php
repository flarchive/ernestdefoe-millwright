<?php

namespace ErnestDefoe\Millwright\Run;

use ErnestDefoe\Millwright\Apply\Swapper;
use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Host\EarlyTranslator;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * Advances a run by exactly one unit of work.
 *
 * This is the answer to the constraint that actually matters. Memory was
 * never the thing stopping updates on shared hosting — `max_execution_time` was,
 * and every other limit that punishes one long operation. So nothing here loops:
 * a call does one item and returns. Progress becomes a function of how many
 * times something calls step(), and it stops mattering whether that something is
 * the admin screen polling, the command line, or a queue worker.
 *
 * A host with a thirty second ceiling can therefore complete an update that
 * takes ten minutes, which no amount of optimisation would have achieved.
 *
 * Two rules it never breaks:
 *
 *   - **It always says what it did.** Calling step() on a finished run returns
 *     that run unchanged rather than doing nothing quietly. Silence is what makes
 *     a stuck update indistinguishable from a working one.
 *   - **It never skips work because something looks busy.** A stale run is
 *     reported to the caller with its age; it is not a reason to refuse. That
 *     refusal, done silently, would let one dead task block every later update
 *     forever.
 */
class StepRunner
{
    /** In the run's folder once Finishing up has been retried: never twice. */
    public const FINALISE_RETRIED = 'finalise.retried';

    /**
     * True when the last call to step() did nothing because another driver was
     * already working on the run. Not an error — the caller should report it and
     * carry on polling.
     */
    protected bool $busy = false;

    /**
     * True when the last call to step() left the run on the same item on
     * purpose — the work is done but its effect is not live yet. The caller
     * should keep polling, and should not treat the pause as progress.
     */
    protected bool $waiting = false;

    /**
     * True when the wait can only be ended by a web request — see
     * NeedsWebRequest. A queue worker or terminal should stop asking.
     */
    protected bool $needsWeb = false;

    /**
     * A factory is preferred over a fixed Steps, so the run id is an argument
     * rather than something the container decided once and remembered. Inside a
     * queue worker — a long-lived process — a remembered one carries the
     * previous run's staging directory and journal into the next run. A bare
     * Steps is still accepted, because tests supply deterministic work with no
     * run of its own.
     *
     * @param callable():int $clock
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $store,
        protected Steps|StepsFactory $steps,
        protected $clock,
        protected ?string $lockDir = null,
    ) {
    }

    protected function stepsFor(string $runId): Steps
    {
        return $this->steps instanceof StepsFactory
            ? $this->steps->for($runId)
            : $this->steps;
    }

    public function wasBusy(): bool
    {
        return $this->busy;
    }

    public function wasWaiting(): bool
    {
        return $this->waiting;
    }

    public function needsWebRequest(): bool
    {
        return $this->needsWeb;
    }

    public function begin(string $id): Run
    {
        $run = Run::start($id, $this->now(), $this->translator->trans('ernestdefoe-millwright.api.run.starting'));
        $this->store->save($run);

        return $run;
    }

    /**
     * One unit of work. Safe to call as often as you like, from anywhere.
     */
    public function step(string $id): Run
    {
        $this->busy = false;
        $this->waiting = false;
        $this->needsWeb = false;

        $run = $this->store->load($id);

        if ($run === null) {
            throw new \RuntimeException("No run called $id");
        }

        if ($run->isFinished()) {
            return $run;
        }

        /*
         * One driver at a time.
         *
         * The whole point of the design is that anything can turn the handle —
         * the admin page polling, the command line, a queue worker — and on a forum
         * that has a queue, two of them WILL run at once. Without this, both
         * read the same index, both do the same item, and a package gets applied
         * twice.
         *
         * Non-blocking on purpose. A second driver arriving mid-step should say
         * "someone else has it" and let the caller poll again, not queue up
         * behind a lock and pile requests on a host that is already busy.
         */
        $lock = $this->acquire($id);

        if ($lock === null) {
            $this->busy = true;

            return $run;
        }

        try {
            return $this->stopIfRequested($run) ?? $this->work($run);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Run $work holding the lock a step of run $id takes, so no driver can
     * step that run meanwhile, or refuse (changing nothing) while one is.
     *
     * The undo holds its run's lock, so it never unwinds files a queue
     * worker is still swapping in. Starting holds the 'site' lock, so two tabs
     * pressing Update at once cannot both see "nothing running" and both start.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function whileHolding(string $id, string $busy, \Closure $work): mixed
    {
        $lock = $this->acquire($id);

        if ($lock === null) {
            throw new RefusedException($busy, 'run_in_progress', 409);
        }

        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return resource|null */
    protected function acquire(string $id)
    {
        $dir = $this->lockDir;

        if ($dir === null) {
            // Built without one: the unit tests that drive a single process.
            return fopen('php://memory', 'r+') ?: null;
        }

        // Without the lock two drivers could do the same item, so a lock
        // directory that cannot be made stops the step rather than skipping it.
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException($this->translator->trans('ernestdefoe-millwright.api.fs.create_failed', ['path' => $dir]));
        }

        $handle = @fopen($dir.'/'.preg_replace('/[^A-Za-z0-9_-]/', '', $id).'.lock', 'c');

        if ($handle === false) {
            return null;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Start Finishing up again, once, for a run that replaced Millwright and
     * failed in that phase.
     *
     * The process that swaps Millwright still holds the old version's
     * classes. Up to 1.26.0 a queue worker carried on into Finishing up
     * anyway, met the new version's classes on disk one by one, and failed on
     * the first changed constructor (edonline, 2026-12-08: 1.25.12 to 1.26.0,
     * "3 passed and exactly 4 expected"). Every file was in place; only the
     * old code could not finish. This version can, and every step of that
     * phase is safe to repeat: `millwright:update --resume` does the same.
     *
     * @return bool whether it was started again
     */
    public function retryFinaliseOnce(string $id): bool
    {
        $run = $this->store->load($id);
        $dir = $this->store->dir().'/'.basename($id);

        $target = Continuation::ownTarget($dir.'/plan.json');

        /*
         * Only while that run's Millwright is the one installed. An undo that
         * died before recording itself leaves the run "failed" over a tree that
         * is already put back (edonline, 2026-12-08); finishing it would act on
         * the wrong tree.
         */
        if ($run === null || $run->state !== Run::FAILED || $run->phase !== 'finalise'
            || is_file($dir.'/'.self::FINALISE_RETRIED) || $target === null || ltrim($target, 'v') !== ltrim((string) $this->installedVersion(), 'v')) {
            return false;
        }

        $lock = $this->acquire($id);

        if ($lock === null) {
            return false;
        }

        try {
            // Read again under the lock: an undo may have finished meanwhile.
            $run = $this->store->load($id);

            if ($run === null || $run->state !== Run::FAILED || $run->phase !== 'finalise' || @file_put_contents($dir.'/'.self::FINALISE_RETRIED, (string) time()) === false) {
                return false;
            }

            $key = 'ernestdefoe-millwright.api.run.retrying_finalise';
            $note = $this->translator->trans($key, ['error' => (string) $run->error]);

            // The forum's strings are still the older version's until this phase clears the caches.
            if ($note === $key) {
                $note = EarlyTranslator::make()->trans($key, ['error' => (string) $run->error]);
            }

            $this->store->save($run->retryingFinalise($this->now(), $note));

            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The Millwright version Composer records as installed: read fresh by every request. */
    protected function installedVersion(): ?string
    {
        return \Composer\InstalledVersions::isInstalled(Swapper::OWN_PACKAGE) ? \Composer\InstalledVersions::getPrettyVersion(Swapper::OWN_PACKAGE) : null;
    }

    /**
     * Stop pressed while a step held the lock: honoured here, between items.
     * Past the phases a stop can end, no new Stop is accepted; one accepted
     * just before is still honoured on the apply phase's first step, which
     * plans the swap and moves nothing.
     */
    protected function stopIfRequested(Run $run): ?Run
    {
        $run = $this->store->load($run->id) ?? $run;

        if ($run->isFinished()) {
            return null;
        }

        $stop = Stopping::allowed($run) ? Stopping::pending($this->store->dir(), $run->id) : Stopping::close($this->store->dir(), $run->id);

        if ($stop !== null && (Stopping::allowed($run) || ($run->phase === 'apply' && $run->total() === 0))) {
            return Stopping::stop($this->translator, $this->store, $run, $stop['name'], $stop['base']);
        }

        return null;
    }

    /**
     * Re-read inside the lock. Between loading it above and taking the lock,
     * another driver may have finished a step — carrying on from the stale
     * copy would repeat that item.
     *
     * Deciding what a phase consists of is itself a unit of work — on a
     * constrained host, planning IS the expensive step, so it must be
     * allowed a whole request of its own rather than being squeezed in
     * before the first item.
     *
     * Saved AFTER the work, which means a process killed in between
     * repeats this item on resume. That is deliberate and it is why
     * doItem must be idempotent: repeating work is recoverable, skipping
     * it silently is not.
     */
    protected function work(Run $run): Run
    {
        $id = $run->id;

        $run = $this->store->load($id) ?? $run;

        if ($run->isFinished()) {
            return $run;
        }

        $phase = $run->phase;
        $item = null;
        $steps = $this->stepsFor($id);

        try {
            if ($run->total() === 0 && $run->index === 0) {
                return $this->listItems($steps, $run);
            }

            $item = $run->current();

            if ($item === null) {
                return $this->leavePhase($run);
            }

            $outcome = $this->doItem($steps, $run, $item);

            if ($outcome instanceof Run) {
                return $outcome;
            }

            $run = $run->advanced($this->now(), $outcome);
            $this->store->save($run);

            if ($run->index >= $run->total()) {
                return $this->leavePhase($run, $steps);
            }

            return $run;
        } catch (Throwable $e) {
            $where = $e instanceof StoppedBeforeChange ? StoppedBeforeChange::STEP : ($item === null ? "$phase (planning)" : "$phase → $item");
            $run = $run->failed($e->getMessage(), $where, $this->now(), $this->failedNote($where, $e->getMessage()));
            $this->store->save($run);

            return $run;
        }
    }

    /** Work out what the phase consists of, and save it; or leave a phase that has nothing to do. */
    protected function listItems(Steps $steps, Run $run): Run
    {
        $items = $steps->itemsFor($run->phase, $run);

        if ($items === []) {
            return $this->leavePhase($run);
        }

        $run = $run->withItems($items, $this->now());
        $this->store->save($run);

        return $run;
    }

    /**
     * One item's work: the line for the log, or the run as it now stands when
     * the item undid itself or is waiting on something.
     */
    protected function doItem(Steps $steps, Run $run, string $item): string|Run|null
    {
        try {
            return $steps->doItem($run->phase, $item, $run);
        } catch (Reverted $reverted) {
            /*
             * The step has already put the tree back; all that is left is
             * to record it as such. Deliberately NOT the ordinary failure
             * path, which would leave the screen offering a rollback of a
             * tree that is already correct.
             */
            $run = $run->revertedAfter(
                $reverted->getMessage(),
                "{$run->phase} → $item",
                [
                    $this->failedNote("{$run->phase} → $item", $reverted->getMessage()),
                    $this->translator->trans('ernestdefoe-millwright.api.run.put_back', ['undone' => $this->undoneList($reverted->undone)]),
                ],
                $this->now()
            );
            $this->store->save($run);

            return $run;
        } catch (NotYet $waiting) {
            /*
             * Not done, not failed — and the index does NOT move.
             *
             * A step that has done everything it can but whose effect is
             * not live yet used to have no way to say so, so it said "done"
             * and put the caveat in the log. The run then went green while
             * the site was still serving code that did not match its own
             * database. Every driver calls step() again on its own, so
             * staying on the item costs nothing.
             */
            $this->waiting = true;
            $this->needsWeb = $waiting instanceof NeedsWebRequest;
            $run = $run->waiting($this->now(), $waiting->getMessage());
            $this->store->save($run);

            return $run;
        }
    }

    /**
     * Move to the next phase that has work, or finish if none has. A phase with
     * nothing to do is passed over in the same call: after a hand-over that
     * finished in its swap step, the run must end without another request,
     * which may never come (HandOverFinish).
     */
    protected function leavePhase(Run $run, ?Steps $steps = null): Run
    {
        // A Stop accepted during this phase's last item is honoured before the
        // next phase can begin (after fetch, that is the swap).
        if (Stopping::allowed($run) && ($stop = Stopping::pending($this->store->dir(), $run->id)) !== null) {
            return Stopping::stop($this->translator, $this->store, $run, $stop['name'], $stop['base']);
        }

        $order = Run::PHASES;
        $at = array_search($run->phase, $order, true);
        $next = $at === false ? null : ($order[$at + 1] ?? null);

        while ($steps !== null && $next !== null && $steps->itemsFor($next, $run) === []) {
            $next = $order[array_search($next, $order, true) + 1] ?? null;
        }

        $run = $next === null
            ? $run->finished($this->now(), $this->translator->trans('ernestdefoe-millwright.api.run.finished'))
            : $run->enteredPhase($next, $this->now(), $this->translator->trans('ernestdefoe-millwright.api.run.finished_phase', ['phase' => $run->phase]));

        $this->store->save($run);

        return $run;
    }

    /** The log line for a failed step. */
    public function failedNote(string $step, string $error): string
    {
        return $this->translator->trans('ernestdefoe-millwright.api.run.failed_during', ['step' => $step, 'error' => $error]);
    }

    /** @param list<string> $undone */
    public function undoneList(array $undone): string
    {
        return implode(', ', $undone) ?: $this->translator->trans('ernestdefoe-millwright.api.run.nothing_to_undo');
    }

    protected function now(): int
    {
        return ($this->clock)();
    }
}
