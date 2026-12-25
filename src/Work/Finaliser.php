<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Apply\Swapping;
use ErnestDefoe\Millwright\Host\CoreVersion;
use ErnestDefoe\Millwright\Host\FlarumUpdater;
use ErnestDefoe\Millwright\Host\Opcache;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Prune\Pruner;
use ErnestDefoe\Millwright\Prune\Retention;
use ErnestDefoe\Millwright\Run\Reverted;
use ErnestDefoe\Millwright\Run\Run;
use GuzzleHttp\ClientInterface;
use RuntimeException;
use Throwable;

/**
 * The finalise phase: make Composer's record, the database, the assets and
 * the caches agree with the files the apply phase swapped in. Also the one
 * piece of it that cannot wait for this phase: bringing the database up to
 * date in the request that swapped Flarum itself.
 *
 * Every item is idempotent by nature, which is what lets a run killed between
 * the work and the saved progress safely do it again.
 */
class Finaliser
{
    public function __construct(
        protected RunContext $run,
        protected Planner $planner,
        protected SiteCheck $site,
        protected ClientInterface $http,
    ) {
    }

    public function finalise(string $item, Run $run): string
    {
        return match ($item) {
            'register' => $this->register(),
            'migrations' => $this->migrate(),
            'assets' => $this->assetsPublished(),
            'caches' => $this->clearCaches(),
            'check the site again' => $this->site->verify($run),
            'tidy the trash' => $this->tidyTrash(),
            /*
             * Last, and it is the step that decides whether any of the others
             * were visible. On a host with opcache.validate_timestamps off, every
             * phase above can succeed and the site carries on serving the old
             * compiled code until PHP is restarted: an update that reports
             * success and changed nothing anybody can see.
             */
            'code cache' => $this->site->codeCache(),
            default => $this->run->translator->trans('ernestdefoe-millwright.api.composer.nothing_to_do'),
        };
    }

    /**
     * Bring the database up to date in the SAME request that swapped core.
     *
     * Once Flarum's files are newer than its database, every request gets
     * the "Update Flarum" page (Millwright's own step endpoint included), so
     * the finalise phase could never be reached from the web, and neither
     * could the undo button. Where a process can be started, `php flarum
     * migrate` runs fresh, on the new code; where it cannot, Flarum's own
     * updater is asked to (see FlarumUpdater). If neither works, this request
     * undoes the update before it ends, because no later one could.
     *
     * @param \Closure(): string|null $inside more work that must succeed for the bridge to count, run in its
     *        try so a failure is put back with everything else (a hand-over's finish: HandOverFinish)
     * @param \Closure(): void|null $guard withdraws the plan's autoload.files entries before Restore moves
     *        files back, as the swap did before moving them (Swapper::guard())
     */
    public function bridgeCore(?\Closure $inside = null, ?\Closure $guard = null): string
    {
        $run = $this->run;
        $ledger = new MigrationLedger($run->translator, $run->workDir);
        $ledger->before($run->forum);
        $was = $run->forum->recordedVersion();

        /*
         * Only a new VERSION puts the forum behind "Update Flarum". A core
         * that moves without one (the nightly build, 2.x-dev, to the release
         * it becomes, both of which say 2.0.0) leaves the site answering, so
         * the migrations step later in this run is still reachable and does
         * the work. Bridging here would undo a correct update: migrate cannot
         * change a version that was already right, and on a host without
         * proc_open Flarum's updater is not there to ask.
         */
        if ($was !== null && $was === CoreVersion::onDisk($run->vendor())) {
            $same = $run->translator->trans('ernestdefoe-millwright.api.composer.core_same_version', ['version' => $was]);

            return $inside === null ? $same : $same.'. '.$inside();
        }

        return $this->protect(function () use ($run, $was, $inside): string {
            $now = $this->migrateCore();

            if ($now === $was) {
                throw new RuntimeException($run->translator->trans('ernestdefoe-millwright.api.composer.core_db_unchanged', ['version' => $was]));
            }

            $moved = $run->translator->trans('ernestdefoe-millwright.api.composer.core_moved', ['from' => $was, 'to' => $now]);

            return $inside === null ? $moved : $moved.'. '.$inside();
        }, $ledger, $guard, 'core_db_failed');
    }

    /**
     * The hand-over by itself, on a forum already on Flarum 2.1: no core
     * moves, but its finish migrates the Extension Manager and changes the
     * enabled list, so a failure is put back database and all, as inside the
     * core bridge, rather than files only.
     *
     * @param \Closure(): string $inside the hand-over's finish
     * @param \Closure(): void|null $guard as for bridgeCore()
     */
    public function bridgeHandOver(\Closure $inside, ?\Closure $guard = null): string
    {
        $ledger = new MigrationLedger($this->run->translator, $this->run->workDir);
        $ledger->before($this->run->forum);

        return $this->protect($inside, $ledger, $guard, 'hand_over_failed');
    }

    /**
     * Run $work with the bridge's protection: marked as started (so a failure is
     * never put back as files only), and on failure the migrations it ran
     * recorded, the enabled list as it was, and everything put back by the
     * migration-aware Restore.
     *
     * @param \Closure(): string $work
     * @param string $failed the message key, `core_db_failed` or `hand_over_failed` (+ `_undone`)
     */
    protected function protect(\Closure $work, MigrationLedger $ledger, ?\Closure $guard, string $failed): string
    {
        $run = $this->run;

        $flag = $run->workDir.'/'.ComposerSteps::BRIDGE_STARTED;
        if (@file_put_contents($flag, (string) time()) === false) {
            throw new RuntimeException($run->translator->trans('ernestdefoe-millwright.api.fs.write_failed', ['path' => $flag]));
        }

        /*
         * Flarum 2.1's migrate re-saves extensions_enabled without any extension
         * whose files are missing, and a swap that removes Millwright has moved
         * its files away by then. Put back as it was if the database step
         * fails, before Restore runs Millwright's own commands (2.1.0-beta.3
         * rehearsal: the put-back left Millwright disabled).
         */
        $enabledBefore = $run->forum->settings->get('extensions_enabled');

        try {
            return $work();
        } catch (Throwable $e) {
            /*
             * What migrate did run before it failed, recorded while the new
             * files (and their down steps) are still in place: without it
             * Restore reverses nothing and the old core runs on a partly
             * migrated database (2.1.0-beta.3 rehearsal: 3 core migrations left).
             */
            $unrecorded = '';

            try {
                $ledger->after($run->forum->db, $run->forum->extensions, $run->vendorPath, $run->forum->log);
            } catch (Throwable $t) {
                // Restore still puts the files and the recorded version back; the admin is told what it could not reverse.
                $unrecorded = ' '.$run->translator->trans('ernestdefoe-millwright.api.composer.migrations_unrecorded', ['error' => $t->getMessage()]);
            }

            if (is_string($enabledBefore)) {
                $run->forum->settings->set('extensions_enabled', $enabledBefore);
            }

            $restore = $run->restore();

            if ($restore === null || ! $restore->possible()) {
                throw new RuntimeException($run->translator->trans('ernestdefoe-millwright.api.composer.'.$failed, ['error' => $e->getMessage()]).$unrecorded);
            }

            /*
             * The marker turns to `back` only once Restore has checked the
             * database and is about to move files, so a cut-off restore is
             * resumed backwards. A refusal (a migration with no down step)
             * leaves it `forward`, so nothing later puts the old core over the
             * migrated database: the next request finishes the swap forwards
             * and reopens the forum on the new files, where Flarum's own
             * updater brings the database the rest of the way.
             */
            $done = $restore->run(function () use ($run, $guard): void {
                Swapping::back($run->translator, $run->vendor());

                if ($guard !== null) {
                    $guard();
                }
            });

            throw new Reverted(
                $run->translator->trans('ernestdefoe-millwright.api.composer.'.$failed.'_undone', ['error' => $e->getMessage()]).($done['note'] !== null ? ' '.$done['note'] : '').$unrecorded,
                $done['undone']
            );
        }
    }

    /** Migrate on the new core's code, and return the version Flarum now records. */
    protected function migrateCore(): ?string
    {
        $run = $this->run;

        if ($run->composer->canSpawn()) {
            if (! $run->registrar()->isRegistered()) {
                $run->registrar()->register();
            }
            // A new process: it compiles the new files itself.
            $this->flarum('migrate');
        } else {
            // Flarum's updater answers from a web worker sharing this worker's
            // compiled code, which must be the new core's before it is asked.
            (new Opcache($run->translator))->clear();
            (new FlarumUpdater($run->translator, $this->http, $run->siteUrl, $run->storagePath))->migrate();
        }

        $now = $run->forum->recordedVersion();

        // The database is now ahead of the web server's compiled code: close
        // that window at once rather than within opcache's own timer.
        $this->site->clearWebCache();

        return $now;
    }

    /**
     * Remove rollback copies no rollback can reach any more.
     *
     * Never fails the run, and never takes long. The update is finished and
     * verified by now; housekeeping that throws must not turn it red and offer
     * to undo correct work, so a failure is reported in the log and left for
     * the nightly prune. The time budget keeps a host that cuts requests at 30
     * seconds from killing this step mid-way: what is left is picked up later.
     */
    protected function tidyTrash(): string
    {
        $translator = $this->run->translator;

        if ($this->run->storagePath === '') {
            return $translator->trans('ernestdefoe-millwright.api.composer.tidy_no_storage');
        }

        try {
            $dir = StorageDir::of($this->run->storagePath);
            $summary = (new Pruner($translator, $dir, new Retention($dir)))->prune('finished update', 10.0);
        } catch (Throwable $e) {
            return $translator->trans('ernestdefoe-millwright.api.composer.tidy_left', ['error' => $e->getMessage()]);
        }

        if ($summary['removed'] === 0) {
            return $translator->trans('ernestdefoe-millwright.api.composer.tidy_nothing');
        }

        return $translator->trans('ernestdefoe-millwright.api.composer.tidy_removed', ['count' => $summary['removed'], 'size' => Pruner::human((int) $summary['freed'])])
            .($summary['complete'] ? '' : ' '.$translator->trans('ernestdefoe-millwright.api.composer.tidy_rest_tonight'));
    }

    /**
     * Clear Flarum's caches, and leave the formatter able to render.
     *
     * `cache:clear` on its own takes post rendering down, and this is not a
     * race: it happens every time on any forum whose cache driver is not the
     * file store, which is every forum running fof/redis.
     *
     * The formatter is two halves that must agree: a serialized renderer cached
     * under `flarum.formatter`, and the generated
     * storage/formatter/Renderer_<hash>.php it is an instance of. cache:clear
     * unlinks that file and flushes the APPLICATION cache, but core gives the
     * formatter its own FileStore, so the entry survives in a different store,
     * names a class whose file is gone, and every post render dies with
     * `__PHP_Incomplete_Class`. `rememberForever` means nothing fixes it later.
     *
     * An earlier version of this method deleted storage/formatter/*.php
     * itself, on the theory that clearing both halves left a consistent state.
     * That was precisely backwards: deleting the file while the entry survives
     * IS the break, so it manufactured the failure it was written to prevent,
     * twice per run. Two live sites went down that way.
     *
     * The repair command forgets the entry through the formatter's OWN cache and
     * rebuilds both halves together.
     */
    protected function clearCaches(): string
    {
        $run = $this->run;

        // A cache left root-owned (a `php flarum cache:clear` run as root while
        // this run waited) would fail the clear below; see StaleCache.
        $setAside = StaleCache::describe(StaleCache::setAside($run->storagePath), $run->translator);

        $this->flarum('cache:clear');
        $this->flarum('millwright:repair-formatter');
        // Before Flarum 2.0.0, cache:clear leaves the compiled bundles as they
        // were: the update's new screen never reached the browser.
        $run->needsFreshCode();
        $rebuilt = (new FlarumCommand($run->translator, $run->installPath, $run->composer, $run->forum->container))->run('millwright:rebuild-assets');
        $warnings = array_values(array_filter(
            array_map('trim', explode("\n", (string) $rebuilt['output'])),
            fn (string $line) => str_starts_with($line, 'Warning:')
        ));

        return $run->translator->trans('ernestdefoe-millwright.api.composer.caches_cleared')
            .($setAside === '' ? '' : '. '.$setAside)
            .($warnings === [] ? '' : '. '.implode(' ', $warnings));
    }

    /**
     * The swap registers in its own step; this is the check that it did, and
     * the fallback for a run carried over from 1.25.10, which left registration
     * to a later request (its marker lived in storage/, where nothing reads it now).
     */
    protected function register(): string
    {
        $run = $this->run;
        $registrar = $run->registrar();

        if (! $registrar->isRegistered()) {
            $run->needsFreshCode();
            $this->planner->editRequirements();
            $registrar->register();
            $this->site->dropStaleCode();
        }

        if ((Swapping::read($run->vendor())['run'] ?? null) === $run->runId()) {
            Swapping::end($run->translator, $run->vendor());
        }

        if ($run->storagePath !== '') {
            @unlink(StorageDir::of($run->storagePath).'/swapping.json');
        }

        return $run->translator->trans('ernestdefoe-millwright.api.composer.registered');
    }

    /** @param list<string> $args */
    protected function composerCommand(array $args, string $note): string
    {
        $result = $this->run->composer->run($args);

        if ($result['code'] !== 0) {
            throw new RuntimeException($this->run->translator->trans('ernestdefoe-millwright.api.composer.composer_failed')."\n".$result['output']);
        }

        return $note;
    }

    /** `flarum migrate`, writing down what it ran so undo can reverse it. See MigrationLedger. */
    protected function migrate(): string
    {
        $run = $this->run;
        $ledger = new MigrationLedger($run->translator, $run->workDir);

        $ledger->before($run->forum);
        $this->flarum('migrate');
        $added = $ledger->after($run->forum->db, $run->forum->extensions, $run->vendorPath, $run->forum->log);

        return $added === []
            ? $run->translator->trans('ernestdefoe-millwright.api.composer.migrations_none')
            : $run->translator->trans('ernestdefoe-millwright.api.composer.migrations_run', ['count' => count($added)]);
    }

    protected function flarum(string $command): void
    {
        /*
         * After the swap, and in a process that has the new code: its own
         * process where the host allows one; otherwise this request, which
         * needsFreshCode() has made sure started after the swap and after
         * opcache let go of the old files. Booting Flarum's commands inside the
         * request that replaced its files would load a half-old, half-new class
         * map.
         *
         * Through the same PhpBinary the Composer phases use. When these
         * disagreed, an update could get through planning, downloading and the
         * swap (every expensive, risky part) and then fail on the last phase
         * because this one alone was spawned with a binary that cannot run a
         * script. Under FPM, PHP_BINARY is php-fpm.
         */
        $this->run->needsFreshCode();

        $result = (new FlarumCommand($this->run->translator, $this->run->installPath, $this->run->composer, $this->run->forum->container))->run($command);

        if ($result['code'] !== 0) {
            throw new RuntimeException($this->run->translator->trans('ernestdefoe-millwright.api.composer.flarum_command_failed', ['command' => $command])."\n".FlarumCommand::excerpt($result['output']));
        }
    }

    /** After a hand-over swap: finish the run here, so it never waits on the admin page. Throws when it cannot. See HandOverFinish. */
    public function finishHandOver(): string
    {
        return (new HandOverFinish($this->run, $this->http))->finish();
    }

    protected function assetsPublished(): string
    {
        $this->flarum('assets:publish');

        return $this->run->translator->trans('ernestdefoe-millwright.api.composer.assets_published');
    }
}
