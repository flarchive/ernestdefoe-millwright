<?php

namespace ErnestDefoe\Millwright\Console;

use ErnestDefoe\Millwright\Console\Concerns\HandsOver;
use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Host\Capability;
use ErnestDefoe\Millwright\Host\PhpBinary;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Host\Web;
use ErnestDefoe\Millwright\Plan\PackageName;
use ErnestDefoe\Millwright\Plan\Repin;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\Starter;
use ErnestDefoe\Millwright\Run\StepRunner;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use ErnestDefoe\Millwright\Work\WorkDir;
use Flarum\Console\AbstractCommand;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * `php flarum millwright:update vendor/name` — the update the admin screen
 * does, driven from a terminal.
 *
 * It is the SAME run. Not a second implementation that happens to call
 * Composer: it writes the same work directory, advances the same phases through
 * the same StepRunner, journals the same way and rolls back the same way. A
 * console command that reimplemented any of that would be a second set of bugs
 * and, worse, a second answer to "what actually happened", which is the one
 * thing this extension exists to keep singular.
 *
 * The difference is only who turns the handle. The screen polls `step` because
 * a browser request may be cut off at thirty seconds; here nothing is going to
 * cut us off, so this loops until the run finishes and prints the log as it
 * goes.
 *
 * It deliberately does NOT nudge a queue worker. On a forum with Horizon,
 * handing the run to a worker as well would mean two drivers on one run — the
 * lock in StepRunner makes that safe rather than corrupting, but it also means
 * this process would sit watching someone else work and could not report a
 * failure as its own exit code. Driving it here keeps the exit code truthful,
 * which is the entire reason to want this in a script.
 *
 * Updates only. Installing something new and removing something installed are
 * both available on the Millwright screen, and removal in particular has guards
 * — is it a direct requirement, is it still enabled — that belong with the
 * screen that can explain them.
 */
class UpdateCommand extends AbstractCommand
{
    use HandsOver;

    /**
     * Log lines already printed, by index.
     *
     * By index and by value, not by counting. A waiting step REPLACES the
     * last line rather than appending (Run::waiting), so a counter would either
     * miss it or repeat everything after it.
     *
     * @var array<int,string>
     */
    protected array $printed = [];

    /** This extension's own package: once a run swaps it, the old code must stop. */
    protected const SELF = 'ernestdefoe/millwright';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected RunStore $runs,
        protected StepRunner $runner,
        protected Starter $starter,
        protected Web $web,
        protected UpdateCheck $updates,
        protected Capability $capability,
        protected Repin $repin,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('millwright:update')
            ->setDescription('Update installed packages, as one checkpointed run that rolls back if it fails.')
            ->addArgument(
                'packages',
                InputArgument::IS_ARRAY,
                'Packages to update, as vendor/name. Leave empty and pass --all for everything the last check found.'
            )
            ->addOption('all', null, InputOption::VALUE_NONE, 'Update every package the last check found a newer version for.')
            ->addOption(
                'repin',
                null,
                InputOption::VALUE_NONE,
                'Allow raising a requirement this site pins to an exact version. Without it, a pinned package is refused rather than silently skipped.'
            )
            ->addOption(
                'allow-prereleases',
                null,
                InputOption::VALUE_NONE,
                'Allow installed pre-releases that the minimum stability no longer allows, by adding a stability flag to their requirements (for example ^2.0@beta). Without it, such a forum is refused, because Composer will not update anything while they are installed.'
            )
            ->addOption('hand-over', null, InputOption::VALUE_NONE, 'On Flarum 2.1 or newer: hand over to Flarum\'s own Extension Manager (installed or updated, enabled in Millwright\'s place, Millwright removed). Undo it from the Extension Manager\'s page.')
            ->addOption('resume', null, InputOption::VALUE_NONE, 'Drive the run already in progress instead of starting a new one.')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Stop waiting after this many seconds.', '3600');
    }

    protected function fire(): int
    {
        if ($this->input->getOption('resume')) {
            return $this->resume();
        }

        if ($this->input->getOption('hand-over')) {
            return $this->handOverAlone();
        }

        $named = $this->packagesNamed();

        if (is_int($named)) {
            return $named;
        }

        if (($code = $this->refuseToStart($named)) !== null) {
            return $code;
        }

        $repin = $this->repinFor($named);

        if (is_int($repin)) {
            return $repin;
        }

        $this->info('Updating '.implode(', ', $named));

        return $this->begin($named, fn () => $repin);
    }

    /**
     * The packages to update, from the arguments or --all, each checked to be
     * a package name; or the exit code when there is nothing to start.
     *
     * @return list<string>|int
     */
    protected function packagesNamed(): array|int
    {
        $named = array_values(array_filter(array_map('strval', (array) $this->input->getArgument('packages'))));
        $all = (bool) $this->input->getOption('all');

        if ($all && $named !== []) {
            $this->error('Name the packages, or pass --all. Both together is ambiguous, so nothing was started.');

            return 1;
        }

        if ($all) {
            $named = array_keys((array) ($this->check()->current($this->paths->base.'/composer.lock')['updates'] ?? []));

            if ($named === []) {
                /*
                 * Exit 0: nothing to do is not a failure, and a script that
                 * runs this nightly should not page anyone over it.
                 */
                $this->info('Everything the last check knows about is already up to date.');

                $this->suggestHandOver();

                if ($this->check()->isStale()) {
                    $this->info('That check is no longer fresh, though — run millwright:check --force first.');
                }

                return 0;
            }
        }

        if ($named === []) {
            $this->error('Name at least one package as vendor/name, or pass --all.');

            return 1;
        }

        foreach ($named as $package) {
            // The only value here that reaches a command line.
            if (! PackageName::valid($package)) {
                $this->error("That is not a package name: $package");

                return 1;
            }
        }

        return $named;
    }

    /**
     * Why this run must not start, as an exit code, or null when it may:
     * a package that is not installed, a host without the memory to resolve,
     * or another run still going.
     *
     * @param list<string> $named
     */
    protected function refuseToStart(array $named): ?int
    {
        if (($refusal = $this->notInstalled($named)) !== null) {
            /*
             * Refused rather than attempted, because `composer update` on a
             * package that is not installed does nothing at all and reports
             * success. A typo would otherwise print a clean run and leave the
             * site exactly as it was.
             */
            $this->error($refusal);

            return 1;
        }

        if ($this->capability->resolveTier() === Capability::NONE) {
            $this->error('This host does not have enough memory for Composer to work out what an update involves. '
                .'Nothing was started. Ask your host to raise memory_limit to 256 MB and try again.');

            return 1;
        }

        $existing = $this->runs->latest();

        if ($existing !== null && ! $existing->isFinished()) {
            $age = time() - $existing->movedAt;

            $this->error("An update is already in progress: {$existing->id}, at {$existing->phase}"
                .($age > 120 ? ', and nothing has moved for '.round($age / 60).' minutes' : '').'.');
            $this->error('Drive it with --resume, or abandon it on the Millwright screen. Nothing was started.');

            return 1;
        }

        return null;
    }

    /**
     * The requirements this run may raise, package => version, or the exit
     * code when a pinned package cannot or may not be moved.
     *
     * A pin with no newer version in the stored check. Straight
     * after a release the check still predates it, so --repin had
     * nothing to raise to: the run went through every step, said
     * "Done." and moved nothing (live box, 2026-10-13, v1.21.2). Ask
     * again before deciding; refuse if there is still nothing newer.
     *
     * The failure this command exists to end. Without the flag
     * we could still start a run, and Composer would answer
     * "Nothing to modify in lock file", exit 0, and the run would
     * go green having moved nothing. Refusing, by name, with the
     * flag that fixes it, is the only honest answer.
     *
     * @param list<string> $named
     * @return array<string,string>|int
     */
    protected function repinFor(array $named): array|int
    {
        $pins = $this->repin->pins($named);

        if (array_diff_key($this->repin->pinned($named), $pins) !== []) {
            $this->info('The last check knows of nothing newer for '
                .implode(', ', array_keys(array_diff_key($this->repin->pinned($named), $pins))).', so checking again first.');
            $this->recheck();
            $pins = $this->repin->pins($named);

            if (($stuck = array_diff_key($this->repin->pinned($named), $pins)) !== []) {
                foreach ($stuck as $package => $constraint) {
                    $this->error("$package is pinned at $constraint and no newer version was found, so an update cannot move it.");
                }

                $this->error('Nothing was started.');

                return 1;
            }
        }

        $repin = [];

        if ($pins !== []) {
            if (! $this->input->getOption('repin')) {
                $this->error(count($pins).' package(s) are pinned to an exact version, so an update cannot move them:');

                foreach ($pins as $package => $pin) {
                    $this->error("  $package is pinned at {$pin['from']} and would have to be raised to {$pin['to']}");
                }

                $this->error('Nothing was started. Pass --repin to raise those requirements to the version the check found.');

                return 1;
            }

            foreach ($pins as $package => $pin) {
                $repin[$package] = $pin['to'];
                $this->info("Raising $package from {$pin['from']} to {$pin['to']}.");
            }
        }

        return $repin;
    }

    /**
     * Finish a run in a fresh process, after this one replaced its own code.
     */
    protected function handOver(Run $run): int
    {
        if (! PhpBinary::forStorage($this->translator, $this->paths->storage)->canSpawn()) {
            $this->error("This update replaced the updater itself, so {$run->id} has to finish with the new code. "
                .'Run `php flarum millwright:update --resume`, or open Millwright in the admin panel.');

            return 1;
        }

        $this->info('This update replaced the updater itself, so a fresh process finishes it with the new code.');

        // Its own output goes straight to this terminal, so the run's progress
        // stays visible: the one process Millwright starts that is not captured.
        $process = proc_open(
            [PHP_BINARY, $this->paths->base.'/flarum', 'millwright:update', '--resume', '--timeout='.(int) $this->input->getOption('timeout')],
            [STDIN, STDOUT, STDERR],
            $pipes,
            $this->paths->base
        );

        return is_resource($process) ? proc_close($process) : 1;
    }

    /**
     * Take over a run somebody else started.
     *
     * Worth having on its own: a run left behind by a browser tab that was
     * closed, or by a worker that died, is exactly the state that used to need
     * someone to know what a work directory was.
     */
    protected function resume(): int
    {
        $run = $this->runs->latest();

        if ($run === null) {
            $this->error('There is no run to resume.');

            return 1;
        }

        /*
         * A run that failed while Finishing up is retried from that phase's
         * first step: the files are already in place and every step there can
         * be repeated. This is how a self-update from a version without the
         * hand-over below finishes: run --resume, and the new code completes it.
         */
        if ($run->state === Run::FAILED && $run->phase === 'finalise') {
            $run = $run->retryingFinalise(time(), $this->translator->trans('ernestdefoe-millwright.api.run.retrying_finalise', ['error' => (string) $run->error]));
            $this->runs->save($run);
            $this->info("Retrying {$run->id} from the start of Finishing up.");

            return $this->pump($run);
        }

        if ($run->isFinished()) {
            $this->info("The last run ({$run->id}) already finished: {$run->state}.");

            return $run->state === Run::DONE ? 0 : 1;
        }

        $this->info("Resuming {$run->id}, at {$run->phase}.");

        return $this->pump($run);
    }

    /**
     * Turn the handle until the run stops, printing what it says as it says it.
     *
     * This process has the old version of this extension loaded. Once
     * its own package has been swapped, the rest must run in a fresh
     * process: the old classes in memory meeting new files on disk
     * fail as soon as a constructor has changed (1.24.0 to 1.25.0,
     * "TranslatorInterface, string given" at Finishing up).
     *
     * The run is NOT abandoned or rolled back here. It is on
     * disk, mid-phase, and resumable — deciding to undo somebody's
     * half-finished update because a timeout elapsed is not this
     * command's call to make.
     */
    protected function pump(Run $run): int
    {
        // Continuation leaves a run alone while the command line drives it (or stopped it on purpose).
        @touch((new WorkDir($this->translator, $this->paths->storage, $run->id))->root().'/'.\ErnestDefoe\Millwright\Run\Continuation::CLI_DRIVEN);

        $deadline = time() + max(60, (int) $this->input->getOption('timeout'));
        $replacedItself = false;

        while (true) {
            $this->emit($run->log);

            if ($run->isFinished()) {
                break;
            }

            if ($run->phase === 'apply' && (in_array(static::SELF, $run->items, true) || (new WorkDir($this->translator, $this->paths->storage, $run->id))->plans(static::SELF))) {
                $replacedItself = true;
            }

            if ($replacedItself && $run->phase === 'finalise') {
                return $this->handOver($run);
            }

            if (time() > $deadline) {
                $this->error("Gave up waiting after {$this->input->getOption('timeout')}s. "
                    ."The run is not lost: {$run->id} is at {$run->phase} and `millwright:update --resume` will carry on.");

                return 1;
            }

            $run = $this->runner->step($run->id);

            if ($this->runner->needsWebRequest()) {
                $this->emit($run->log);
                $this->error("This host cannot start separate processes, so the rest of {$run->id} has to run from "
                    .'the web: open Millwright in the admin panel and it will carry on from here.');

                return 1;
            }

            if ($this->runner->wasBusy() || $this->runner->wasWaiting()) {
                // Another driver has it, or the work is done but not live yet.
                $this->pause();
            }
        }

        return $this->finished($run);
    }

    /** Say how the run ended, and exit with a code that does not overstate it. */
    protected function finished(Run $run): int
    {
        if ($run->state === Run::DONE && $this->movedNothing($run)) {
            /*
             * Green, and nothing changed. Whatever the reason — a dependency
             * holding it back, a constraint — the exit code must not say this
             * update happened. The plan's own sentence is in the log above.
             */
            $this->error("Finished, but nothing moved: {$run->id} changed no package. See the log above for why.");

            return 1;
        }

        if ($run->state === Run::DONE) {
            $this->info('Done.');

            return 0;
        }

        if ($run->state === Run::ROLLBACK) {
            // The run's message says whether the site answers again, checked over HTTP.
            $this->error("Rolled back at {$run->errorStep}: {$run->error}");

            return 1;
        }

        $this->error("Failed at {$run->errorStep}: {$run->error}");

        // Working out what changes touches neither vendor/ nor the database.
        if (str_starts_with((string) $run->errorStep, 'plan')) {
            $this->error('Nothing was changed. Fix the cause and run this again.');

            return 1;
        }

        $this->error("Nothing was rolled back automatically. Roll {$run->id} back from the Millwright screen, "
            .'or fix the cause and run this again.');

        return 1;
    }

    /**
     * Print log lines that are new, or that have changed in place.
     *
     * @param list<string> $log
     */
    protected function emit(array $log): void
    {
        foreach ($log as $i => $line) {
            if (($this->printed[$i] ?? null) === $line) {
                continue;
            }

            $this->printed[$i] = $line;
            $this->info('  '.$line);
        }
    }

    /** Which of these the site does not actually have, if any. */
    protected function notInstalled(array $packages): ?string
    {
        $lock = @file_get_contents($this->paths->base.'/composer.lock');

        if ($lock === false) {
            // Nothing to check against; the plan phase will say so properly.
            return null;
        }

        $data = (array) json_decode($lock, true);
        $have = [];

        foreach (array_merge((array) ($data['packages'] ?? []), (array) ($data['packages-dev'] ?? [])) as $package) {
            if (isset($package['name'])) {
                $have[(string) $package['name']] = true;
            }
        }

        $missing = array_values(array_filter($packages, fn (string $p): bool => ! isset($have[$p])));

        if ($missing === []) {
            return null;
        }

        return implode(', ', $missing).' is not installed, so there is nothing to update. '
            .'Install it from the Millwright screen first. Nothing was started.';
    }

    /**
     * Start through the same Starter as the admin screen, under the same lock,
     * then drive the run here.
     *
     * @param list<string> $packages
     * @param \Closure(): array<string,string> $repin
     */
    protected function begin(array $packages, \Closure $repin, string $handOver = ''): int
    {
        try {
            $run = $this->starter->start($packages, 'update', $repin, (bool) $this->input->getOption('allow-prereleases'), $handOver);
        } catch (RefusedException $e) {
            $message = $e->getMessage();
            $this->error(str_ends_with($message, 'Nothing was started.') ? $message : $message.' Nothing was started.');

            if ($e->getType() === 'locked_prereleases') {
                $this->error('Pass --allow-prereleases to continue.');
            }

            return 1;
        }

        return $this->pump($run);
    }

    /** An update whose plan was worked out and came to nothing. */
    protected function movedNothing(Run $run): bool
    {
        $plan = (new WorkDir($this->translator, $this->paths->storage, $run->id))->root().'/plan.json';

        return is_file($plan) && ((StateFile::read($plan))['changes'] ?? null) === [];
    }

    /**
     * Ask Packagist and the site's protected repositories again, as
     * millwright:check --force does. Overridable so the tests need no network.
     */
    protected function recheck(): void
    {
        $this->check()->refreshSite($this->translator, $this->paths->base, $this->web, 120.0);
    }

    protected function check(): UpdateCheck
    {
        return $this->updates;
    }

    /**
     * Overridable so the tests can drive a run without waiting on a clock.
     */
    protected function pause(): void
    {
        usleep(500_000);
    }
}
