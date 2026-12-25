<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Apply\Applier;
use ErnestDefoe\Millwright\Apply\Journal;
use ErnestDefoe\Millwright\Apply\Restore;
use ErnestDefoe\Millwright\Run\Drivers;
use ErnestDefoe\Millwright\Run\Steps;
use ErnestDefoe\Millwright\Run\StepsFactory;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\ClientInterface;

/**
 * Assembles a run's Composer, downloader and applier around that run's own
 * scratch space.
 *
 * Everything here is derived from the id, and nothing is remembered between
 * calls: hand it a run id and it builds the whole apparatus for that run, which
 * is what lets a driver holding nothing but an id — a queue worker, the
 * command line, an admin page that has just been reopened — pick up work it did not start.
 */
class ComposerStepsFactory implements StepsFactory
{
    /**
     * `$config` is not optional, and must not be made optional again.
     *
     * It was `?Config $config = null`, and the one place that constructs this
     * did not pass it. The result was silent: no error, no warning, just an
     * empty site address, and with it a health check and an automatic rollback
     * that never ran anywhere. A required parameter turns that into a failure
     * at construction, where somebody would see it.
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected Config $config,
        protected Forum $forum,
        protected ClientInterface $http,
        protected Drivers $drivers,
    ) {
    }

    /**
     * The site's OWN configured address, and an empty string when there
     * isn't one.
     *
     * Not a guess from the request, because the process that runs a step is
     * usually a queue worker with no request to guess from. And empty rather
     * than a fallback like localhost: a health check pointed at the wrong place
     * is worse than none, since it would either pass while the real site is
     * down or fail while it is fine — and the second one now undoes updates.
     */
    protected function siteUrl(): string
    {
        try {
            $url = (string) $this->config->url();
        } catch (\Throwable $e) {
            $this->forum->log->warning('[millwright] config.php has no usable url, so updates will not be judged by whether the site answers: '.$e->getMessage());

            return '';
        }

        return str_starts_with($url, 'http') ? rtrim($url, '/').'/' : '';
    }

    /** Composer for this forum, through the PHP binary the admin chose if any. */
    protected function composer(): ComposerRunner
    {
        return new ComposerRunner(
            $this->translator,
            $this->paths->base,
            null,
            $this->paths->storage.'/.composer',
            (new \ErnestDefoe\Millwright\Host\PhpOverride($this->translator, $this->paths->storage))->get()
        );
    }

    /**
     * The undo for one run: the same Restore the run uses when it undoes
     * itself. Two copies of "put it back" (one for the button, one for the
     * automatic path) is exactly the pair that drifts, and the half that
     * drifts is Composer's record, which fails silently and months later.
     */
    public function restoreFor(string $runId): Restore
    {
        $workDir = new WorkDir($this->translator, $this->paths->storage, $runId);

        return new Restore(
            $this->translator,
            $this->forum,
            $this->paths->vendor,
            $this->paths->base,
            $workDir->root(),
            $workDir->trash(),
            new Journal($this->translator, $workDir->journalPath()),
            $this->composer(),
            $this->paths->storage
        );
    }

    public function for(string $runId): Steps
    {
        $workDir = new WorkDir($this->translator, $this->paths->storage, $runId);
        $journal = new Journal($this->translator, $workDir->journalPath());

        $composer = $this->composer();

        $run = new RunContext(
            $this->translator,
            $this->paths->base,
            $workDir->root(),
            $composer,
            $journal,
            $this->forum,
            $workDir->requested(),
            $workDir->mode(),
            $this->paths->vendor,
            $this->paths->storage,
            $this->siteUrl(),
            $workDir->repin(),
            $workDir->allow(),
            $workDir->handOver()
        );

        return ComposerSteps::for(
            $run,
            new Fetcher($this->translator, $this->http, $workDir->staging(), $this->paths->base.'/auth.json'),
            new Applier($this->translator, $this->paths->vendor, $workDir->staging(), $workDir->trash(), $journal),
            $this->http,
            $this->drivers
        );
    }
}
