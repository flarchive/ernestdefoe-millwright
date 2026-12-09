<?php

namespace ErnestDefoe\Millwright\Api\Controller;

use ErnestDefoe\Millwright\Host\Capability;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Plan\Repin;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\StepRunner;
use ErnestDefoe\Millwright\Work\Forum;
use ErnestDefoe\Millwright\Work\PendingUndo;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Everything the admin screen draws, in one read.
 *
 * Polled while a run is going, so it never advances a run, never starts one
 * and never repairs anything. Mixing "tell me the state" with "make something
 * happen" is how a page refresh ends up starting a second update.
 *
 * Two things it does finish, because the admin already asked for them: the
 * database half of an undo, which has to run on a request booted after the
 * files were put back (see PendingUndo), and this is the request the page
 * always makes next; and, once, Finishing up after an update that replaced
 * Millwright failed there in a process that still had the old code (see
 * StepRunner::retryFinaliseOnce). That only marks the run as running again:
 * the page's own steps, or visitors (Continuation), carry it on.
 */
class StateController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected ExtensionManager $extensions,
        protected Paths $paths,
        protected RunStore $runs,
        protected Forum $forum,
        protected UpdateCheck $check,
        protected Capability $capability,
        protected StepRunner $runner,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $run = $this->runs->latest();

        if ($run !== null && $this->runner->retryFinaliseOnce($run->id)) {
            $run = $this->runs->load($run->id);
        }

        $undoError = PendingUndo::finish($this->translator, $run, $this->paths, $this->forum);

        // Read once for the update check and the cards alike: this is polled.
        $lock = StateFile::read($this->paths->base.'/composer.lock');
        $composerJson = StateFile::read($this->paths->base.'/composer.json');
        $cached = $this->check->currentFor($lock, $composerJson);

        return new JsonResponse([
            'host' => $this->capability->report(),
            'installed' => $this->installed($cached['updates'] ?? [], $lock, $composerJson),
            'run' => $this->runs->present($run),
            'undoError' => $undoError,
            'history' => $this->runs->history(),
            'runIsStale' => $run !== null && $run->isStale(time()),
            /*
             * Sent with its age and its blind spots, never as a bare count.
             * "3 updates" is a claim; "3 updates, checked 2 hours ago, and 4
             * packages could not be checked at all" is the truth, and the second
             * is what lets somebody decide whether to trust it.
             */
            'updates' => [
                'available' => $cached['updates'] ?? [],
                'checkedAt' => $cached['checkedAt'] ?? null,
                'stale' => $this->check->isStale(),
                'uncheckable' => $cached['uncheckable'] ?? [],
                /*
                 * Separate from uncheckable on purpose: a branch install has no
                 * version to compare, which is not the same as a package we
                 * could not reach — and calling it a failure reads as a problem
                 * where there is none.
                 */
                'tracking' => $cached['tracking'] ?? [],
            ],
        ]);
    }

    /**
     * A HINT from the cheap Packagist check, not a promise. It
     * means "a newer version exists", not "you can have it" — only
     * the plan answers that, and the screen has to keep the two
     * apart or the badge becomes something people learn to ignore.
     *
     * The screen has to know a requirement is an exact pin,
     * because that changes what pressing Update means: not "fetch
     * the newer version" but "change what this forum requires, then
     * fetch it". Two different acts, and the second one edits
     * composer.json.
     *
     * Reported so the SCREEN can explain, rather than the apply
     * refusing later. Composer installs a path repository as a
     * symlink into a checkout on this machine — the way every
     * extension developer runs their own work. Millwright will not
     * replace one, and finding that out after planning and
     * downloading is a worse way to learn it than not being offered
     * the button.
     *
     * Libraries the forum requires itself, beside its extensions. They
     * have no settings page, so they never had a card, and an update to
     * one (fof/redis 2.0.0) went unseen. Dependencies pulled in by other
     * packages are left out: nobody chose those.
     *
     * @param array<string,mixed> $lock
     * @param array<string,mixed> $composerJson
     * @return list<array<string,mixed>>
     */
    protected function installed(array $updates, array $lock, array $composerJson): array
    {
        $require = (array) ($composerJson['require'] ?? []);
        $out = [];

        foreach ($this->extensions->getExtensions() as $extension) {
            $out[] = [
                'id' => $extension->getId(),
                'name' => $extension->getTitle(),
                'package' => $extension->name,
                'version' => $extension->getVersion(),
                'icon' => $extension->getIcon(),
                'enabled' => $this->extensions->isEnabled($extension->getId()),
                'update' => $updates[$extension->name] ?? null,
                'constraint' => $require[$extension->name] ?? null,
                'raise' => self::raise($updates[$extension->name] ?? null, $require[$extension->name] ?? null),
                'pathInstall' => is_link($this->paths->vendor.'/'.$extension->name),
            ];
        }

        $extensions = array_flip(array_column($out, 'package'));

        foreach (array_merge((array) ($lock['packages'] ?? []), (array) ($lock['packages-dev'] ?? [])) as $package) {
            $name = (string) ($package['name'] ?? '');

            if ($name === '' || $name === 'flarum/core' || isset($extensions[$name]) || ! isset($require[$name])) {
                continue;
            }

            $out[] = [
                'id' => $name,
                'name' => $name,
                'package' => $name,
                'version' => (string) ($package['version'] ?? ''),
                'icon' => null,
                'enabled' => null,
                'library' => true,
                'update' => $updates[$name] ?? null,
                'constraint' => $require[$name],
                'raise' => self::raise($updates[$name] ?? null, $require[$name]),
                'pathInstall' => is_link($this->paths->vendor.'/'.$name),
            ];
        }

        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * The requirement Update has to raise first, so the card asks before it
     * edits composer.json instead of running a resolve that cannot move.
     */
    protected static function raise(mixed $update, mixed $constraint): ?string
    {
        $to = is_array($update) ? ($update['to'] ?? null) : null;

        return is_string($to) && is_string($constraint) ? Repin::raise($constraint, $to) : null;
    }
}
