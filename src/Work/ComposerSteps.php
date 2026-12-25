<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Apply\Applier;
use ErnestDefoe\Millwright\Apply\Rollback;
use ErnestDefoe\Millwright\Apply\SwapFinisher;
use ErnestDefoe\Millwright\Apply\Swapper;
use ErnestDefoe\Millwright\Apply\Swapping;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Plan\CoreSubclasses;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Run\Drivers;
use ErnestDefoe\Millwright\Run\HandOverUndone;
use ErnestDefoe\Millwright\Run\Reverted;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\Steps;
use ErnestDefoe\Millwright\Run\StoppedBeforeChange;
use Flarum\Extension\Extension;
use GuzzleHttp\ClientInterface;
use RuntimeException;

/**
 * A real update, broken into pieces small enough that no single one needs a long
 * request.
 *
 * This is where the four phases stop being an idea and become Composer, HTTP and
 * renames. This class only says what the units are and in what order, and does
 * the two that are one call each (download a package, swap a package). The
 * work of the others is in Planner, SiteCheck and Finaliser; the difficulty of
 * making each unit small, repeatable and honest is in LockDiff, Fetcher and
 * Applier.
 *
 * Every doItem() has to be safe to run twice. The driver saves progress AFTER
 * the work, so a process killed in between asks for the same item again on
 * resume. Fetch checks whether the package is already staged; apply's stash is a
 * no-op when the source is already gone; the finalise commands are all
 * idempotent by nature. That is a property to preserve, not an accident.
 */
class ComposerSteps implements Steps
{
    public const SWAP = 'put the new files in place';

    /** Written before the core bridge migrates: from then on files are never put back over the database. */
    public const BRIDGE_STARTED = SwapFinisher::BRIDGE_STARTED;

    public function __construct(
        protected RunContext $run,
        protected Planner $planner,
        protected Fetcher $fetcher,
        protected Applier $applier,
        protected SiteCheck $site,
        protected Finaliser $finaliser,
        protected Drivers $drivers,
    ) {
    }

    /**
     * Stop, with nothing changed, when an enabled extension subclasses part of
     * Flarum and calls a method the new Flarum, already downloaded, no longer
     * has (Plan\CoreSubclasses). irmmr/flarum-ext-rtl on 2.1 failed every
     * stylesheet; the update had to be the thing that said so, before the swap.
     *
     * @param list<Change> $plan
     */
    protected function refuseBrokenSubclasses(array $plan): void
    {
        $run = $this->run;
        $targetCore = $run->workDir.'/staging/flarum/core/src';

        if (! $this->movesCore($plan) || ! is_dir($targetCore)) {
            return;
        }

        $changing = [];
        $version = '';
        foreach ($plan as $change) {
            $changing[$change->package] = $change->op;
            $version = $change->package === 'flarum/core' ? (string) $change->to : $version;
        }

        $enabled = json_decode((string) $run->forum->settings->get('extensions_enabled', '[]'), true);
        $dirs = [];

        foreach (CoreSubclasses::extensions(array_values((array) (RunContext::readJson($run->installPath.'/composer.lock')['packages'] ?? []))) as $name) {
            if (($changing[$name] ?? null) === Change::REMOVE || ! in_array(Extension::nameToId($name), is_array($enabled) ? $enabled : [], true)) {
                continue;
            }

            $dirs[$name] = isset($changing[$name]) ? $run->workDir.'/staging/'.$name : $run->vendor().'/'.$name;
        }

        $broken = CoreSubclasses::broken($dirs, $targetCore);

        if ($broken === []) {
            return;
        }

        $this->planner->startFromSaved();
        $first = $broken[0];

        throw new StoppedBeforeChange($run->translator->trans('ernestdefoe-millwright.api.composer.subclass_broken', [
            'package' => $first['package'],
            'parent' => $first['parent'],
            'methods' => implode('(), ', $first['missing']).'()',
            'version' => $version,
            'others' => count($broken) > 1 ? ' '.$run->translator->trans('ernestdefoe-millwright.api.composer.subclass_broken_more', ['list' => implode(', ', array_unique(array_column(array_slice($broken, 1), 'package')))]) : '',
        ]));
    }

    /** One run's steps, with its phases wired to each other. */
    public static function for(RunContext $run, Fetcher $fetcher, Applier $applier, ClientInterface $http, Drivers $drivers): self
    {
        $planner = new Planner($run);
        $site = new SiteCheck($run, $http);

        return new self($run, $planner, $fetcher, $applier, $site, new Finaliser($run, $planner, $site, $http), $drivers);
    }

    public function itemsFor(string $phase, Run $run): array
    {
        return match ($phase) {
            'plan' => ['check the site', 'work out what changes', SourceOnly::STEP, 'check file permissions'],
            'fetch' => array_map(fn (Change $c) => $c->package, $this->run->downloadable()),
            // One item: see Swapper for why the swaps are not spread over steps.
            'apply' => $this->run->plan() === [] ? [] : [self::SWAP],
            /*
             * 'tidy the trash' is LAST, after the site has been checked: an
             * update that is about to be undone automatically must not have its
             * housekeeping run first. Its copies would be kept anyway (this
             * run is the newest) but there is no reason to find out.
             *
             * Nothing, when the plan moved nothing. Migrating, publishing
             * assets and clearing every cache on a site that did not change is
             * all cost and no update, and it is what let a run that moved
             * nothing look exactly like one that did (live box, 2026-10-13).
             */
            // Nothing left after a hand-over finished in its swap step (HandOverFinish).
            'finalise' => ($this->run->hasPlan() && $this->run->plan() === [] && ($this->run->planFile()['metadataOnly'] ?? []) === []) || HandOverFinish::done($this->run->workDir)
                ? []
                : ['register', 'migrations', 'assets', 'caches', 'code cache', 'check the site again', 'tidy the trash'],
            default => [],
        };
    }

    public function doItem(string $phase, string $item, Run $run): ?string
    {
        return match ($phase) {
            'plan' => match ($item) {
                'check the site' => $this->site->baseline(),
                'check file permissions' => $this->planner->checkPermissions(),
                SourceOnly::STEP => (new SourceOnly($this->run, $this->fetcher, $this->planner->startFromSaved(...)))->find(),
                default => $this->planner->resolve(),
            },
            'fetch' => $this->fetchOne($item),
            'apply' => $this->swap(),
            'finalise' => $this->finaliser->finalise($item, $run),
            default => null,
        };
    }

    protected function fetchOne(string $package): string
    {
        $plan = $this->run->planFile();
        $source = $plan['sources'][$package] ?? null;

        if ($source === null) {
            throw new RuntimeException(
                $this->run->translator->trans('ernestdefoe-millwright.api.composer.no_archive', ['package' => $package])
            );
        }

        $this->fetcher->fetch($package, $source);

        return $this->run->translator->trans('ernestdefoe-millwright.api.composer.downloaded', ['package' => $package]);
    }

    /**
     * Every package swapped, the autoloader rebuilt and, for a core that moved,
     * the database brought up to date, all in ONE step and in that order, before
     * the forum reopens. Requests meanwhile get "being updated" (Run\Unfinished).
     * A failure before the core bridge puts everything back; the bridge undoes
     * itself with the migration-aware Restore.
     */
    protected function swap(): string
    {
        $run = $this->run;
        $plan = $run->plan();
        $finisher = $this->finisher();
        $vendor = $run->vendor();

        // Only this run's own marker is acted on: another run's (a put-back the
        // command line started over) is left for the next web request to settle.
        $marker = Swapping::read($vendor);

        if (Swapping::present($vendor) && ($marker['run'] ?? null) !== $run->runId()) {
            throw new RuntimeException($run->translator->trans('ernestdefoe-millwright.api.run.swap_other_run', ['run' => (string) ($marker['run'] ?? '?')]));
        }

        // A put-back that was cut off is only ever carried on backwards (a forward
        // marker written here would finish over half-restored packages).
        if ($finisher->putBackDone()) {
            $finisher->reopen();

            throw new Reverted($run->translator->trans('ernestdefoe-millwright.api.run.put_back_resumed'), []);
        }

        if (($marker['direction'] ?? null) === Swapping::BACK) {
            throw new Reverted($run->translator->trans('ernestdefoe-millwright.api.run.put_back_resumed'), $finisher->putBack($plan));
        }

        // Before anything moves: an extension that would break on the new Flarum stops the run here.
        $this->refuseBrokenSubclasses($plan);

        $this->planner->editRequirements();

        // A hand-over removes Millwright: no StepJob of ours may be left waiting for a worker started after it.
        if (HandOver::applies($plan)) {
            $this->drivers->forgetQueued($run->runId());
        }

        // Registration runs in this process after the swap: load our own classes
        // first, so a run that replaces Millwright never mixes two versions of them.
        SwapFinisher::preload();

        if ($run->storagePath !== '') {
            Swapping::begin($run->translator, $vendor, $run->storagePath, $run->runId());
        }

        try {
            $result = $finisher->finishOrPutBack($plan, $this->beforeReopen($plan));
        } catch (Reverted $e) {
            throw new Reverted($e->getMessage().' '.$this->site->afterPutBack(), $e->undone);
        }

        $notes = [$run->translator->trans('ernestdefoe-millwright.api.composer.swapped', ['count' => count($plan)])];

        if ($result['prunedFiles']) {
            $notes[] = $run->translator->trans('ernestdefoe-millwright.api.composer.autoload_files_pruned');
        }

        $notes[] = $run->translator->trans('ernestdefoe-millwright.api.composer.registered');

        if ($result['bridged'] !== null) {
            $notes[] = $result['bridged'];
        }

        return implode('. ', $notes);
    }

    protected function finisher(): SwapFinisher
    {
        $run = $this->run;
        $vendor = $run->vendor();

        return new SwapFinisher(
            $run->translator,
            new Swapper($run->translator, $this->applier, $run->journal, $vendor),
            $run->registrar(),
            new Rollback($run->translator, $vendor, StorageDir::of($run->storagePath).'/trash', $run->journal, $run->installPath, $run->workDir),
            $vendor,
            $run->workDir,
            fn () => $this->site->dropStaleCode(),
        );
    }

    /**
     * What has to happen after the rebuild and before the forum reopens: the
     * core database bridge, and the hand-over to Flarum's Extension Manager.
     *
     * @param list<Change> $plan
     * @return \Closure():string|null
     */
    protected function beforeReopen(array $plan): ?\Closure
    {
        $core = $this->movesCore($plan);
        $handOver = HandOver::applies($plan);

        if (! $core && ! $handOver) {
            return null;
        }

        return function () use ($core, $handOver, $plan): string {
            // Read before the bridge migrates: Flarum 2.1's migrate re-saves the list without missing extensions.
            $enabledBefore = (string) $this->run->forum->settings->get('extensions_enabled', '[]');
            $handOverNotes = $handOver ? fn (): string => $this->handOver($enabledBefore) : null;

            $guard = fn () => (new Swapper($this->run->translator, $this->applier, $this->run->journal, $this->run->vendor()))->guard($plan);

            // A hand-over finishes inside the bridge: if it cannot, the bridge puts everything back.
            if ($core) {
                return $this->finaliser->bridgeCore($handOverNotes, $guard);
            }

            // Alone, on a forum already on Flarum 2.1: protected the same way.
            return $handOverNotes !== null ? $this->finaliser->bridgeHandOver($handOverNotes, $guard) : '';
        };
    }

    /** Flarum's Extension Manager enabled in Millwright's place, and the run finished here (HandOverFinish). */
    protected function handOver(string $before): string
    {
        $settings = $this->run->forum->settings;
        $enabled = json_decode((string) $settings->get('extensions_enabled', '[]'), true);
        $settings->set('extensions_enabled', json_encode(HandOver::enabled(is_array($enabled) ? array_values($enabled) : [])));

        $finished = $this->finaliser->finishHandOver();

        // What an undo from the Extension Manager puts back (Run\HandOverUndone).
        if ($this->run->storagePath !== '') {
            HandOverUndone::remember($this->run->storagePath, $this->run->runId(), $before);
        }

        return $this->run->translator->trans('ernestdefoe-millwright.api.composer.handed_over').'. '.$finished;
    }

    /** @param list<Change> $plan */
    protected function movesCore(array $plan): bool
    {
        foreach ($plan as $change) {
            if ($change->package === 'flarum/core' && $change->op === Change::REPLACE) {
                return true;
            }
        }

        return false;
    }
}
