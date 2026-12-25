<?php

namespace ErnestDefoe\Millwright\Api\Controller;

use ErnestDefoe\Millwright\Discover\Compatibility;
use ErnestDefoe\Millwright\Discover\Packagist;
use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Host\Capability;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Plan\CorePrerelease;
use ErnestDefoe\Millwright\Plan\CoreUpgrade;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Plan\PackageName;
use ErnestDefoe\Millwright\Plan\Repin;
use ErnestDefoe\Millwright\Run\Drivers;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\Starter;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Application;
use Flarum\Foundation\Paths;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Start an update.
 *
 * Every refusal here says why, in words aimed at the person reading them.
 * Refusing silently when anything looks busy is how one dead task blocks every
 * later update forever, with the admin left looking at a spinner and no
 * explanation anywhere.
 */
class StartController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $runs,
        protected Starter $starter,
        protected Drivers $drivers,
        protected Paths $paths,
        protected ExtensionManager $extensions,
        protected Application $app,
        protected Packagist $packagist,
        protected Capability $capability,
        protected Repin $repin,
        protected UpdateCheck $updates,
    ) {
    }

    /**
     * A replaced package is never installed under its old name, whatever
     * the screen showed. Installing v17development/flarum-seo gave forums
     * FoF SEO under the wrong id, which then refused to enable
     * (discuss.flarum.org d/40012). Asked here, on the server, so a stale tab
     * or a hand-made request cannot get round it; the verdict is the cached one
     * the Find tab already fetched, so this costs nothing in the usual case.
     *
     * @param list<string> $packages
     */
    protected function replaced(array $packages): ?string
    {
        $verdicts = $this->packagist->verdicts(array_slice($packages, 0, 5), new Compatibility(ltrim($this->app->version(), 'v')));

        foreach ($verdicts as $name => $verdict) {
            if (! empty($verdict['replaced'])) {
                return $verdict['replacedBy']
                    ? $this->translator->trans('ernestdefoe-millwright.api.start.replaced_by', ['name' => $name, 'replacement' => $verdict['replacedBy']])
                    : $this->translator->trans('ernestdefoe-millwright.api.start.replaced', ['name' => $name]);
            }
        }

        return null;
    }

    /**
     * Why these packages cannot be removed, if they cannot.
     *
     * @param list<string> $packages
     */
    protected function cannotRemove(array $packages): ?string
    {
        $json = StateFile::read($this->paths->base.'/composer.json');
        $direct = array_merge((array) ($json['require'] ?? []), (array) ($json['require-dev'] ?? []));

        foreach ($packages as $package) {
            /*
             * Only what this site asked for itself: `composer remove` on something this site never asked for
             * fails with a message about a package not being required, which
             * reads like a bug. An extension that arrived as somebody else's
             * dependency goes when that dependency goes, and not before.
             */
            if (! isset($direct[$package])) {
                return $this->translator->trans('ernestdefoe-millwright.api.start.not_direct', ['package' => $package]);
            }

            /*
             * Disabled first, and the reason is ordering: taking the files away from an extension that is still
             * switched on leaves Flarum with an enabled extension it cannot
             * load. Disabling first is one click, and it is the click that makes
             * the removal safe.
             */
            if ($this->isEnabled($package)) {
                return $this->translator->trans('ernestdefoe-millwright.api.start.still_enabled', ['package' => $package]);
            }
        }

        return null;
    }

    protected function isEnabled(string $package): bool
    {
        foreach ($this->extensions->getExtensions() as $extension) {
            if ($extension->name === $package) {
                return $this->extensions->isEnabled($extension->getId());
            }
        }

        return false;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $body = (array) $request->getParsedBody();
        $packages = array_values(array_filter((array) Arr::get($body, 'packages', [])));

        $mode = in_array(Arr::get($body, 'mode'), ['install', 'remove'], true)
            ? (string) Arr::get($body, 'mode')
            : 'update';

        $handOver = '';
        $requirements = null;
        $alone = $mode === 'update' && ! in_array('flarum/core', $packages, true) && filter_var(Arr::get($body, 'handOver', false), FILTER_VALIDATE_BOOL);

        if ($alone) {
            [$packages, $handOver] = $this->handOverAlone();
        }

        $this->refuseWhatCannotRun($packages, $mode);

        if ($mode === 'update' && ! $alone && in_array('flarum/core', $packages, true)) {
            [$packages, $handOver, $requirements] = $this->coreUpdate($packages, $body);
        }

        $run = $this->starter->start(
            $packages,
            $mode,
            // A Flarum pre-release sets its own requirements (Plan\CorePrerelease); every other run asks repinFor().
            fn () => $requirements ?? $this->repinFor($packages, $body, $mode),
            filter_var(Arr::get($body, 'allowPrereleases', false), FILTER_VALIDATE_BOOL),
            $handOver
        );

        // A worker if there is one; the page keeps polling either way.
        $queued = $this->drivers->nudge($run->id);

        return new JsonResponse([
            'run' => $this->runs->present($run),
            'queued' => $queued,
            'driver' => $this->drivers->describe(),
        ]);
    }

    /**
     * Refuse, changing nothing, a request that names something other than a
     * package, names nothing, or asks for what this forum cannot do.
     *
     * @param list<string> $packages
     */
    protected function refuseWhatCannotRun(array $packages, string $mode): void
    {
        foreach ($packages as $package) {
            // The only user-supplied value that reaches a command line.
            if (! PackageName::valid((string) $package)) {
                throw new ValidationException(['packages' => $this->translator->trans('ernestdefoe-millwright.api.start.not_a_package', ['package' => (string) $package])]);
            }
        }

        if ($packages === []) {
            throw new ValidationException(['packages' => $this->translator->trans('ernestdefoe-millwright.api.start.nothing_selected')]);
        }

        if ($mode === 'install' && ($refusal = $this->replaced($packages)) !== null) {
            throw new RefusedException($refusal, 'package_replaced');
        }

        if ($mode === 'remove' && ($refusal = $this->cannotRemove($packages)) !== null) {
            throw new RefusedException($refusal, 'cannot_remove_package');
        }

        if ($this->capability->resolveTier() === Capability::NONE) {
            throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.start.not_enough_memory'), 'not_enough_memory');
        }
    }

    /**
     * "Update Flarum": what the new core refuses comes along in the same
     * resolve, and from 2.1 the hand-over to Flarum's Extension Manager too,
     * when the admin said yes to it. With `prerelease`, the target is the
     * newest beta or RC the check found, reached through requirements that
     * allow it (Plan\CorePrerelease) rather than the forum's stability rules.
     *
     * As with pins, the browser only asks WHETHER. The version is the one this
     * site's own update check offered, and what the new core refuses is read
     * from that check, never from the request.
     *
     * @param list<string> $packages
     * @param array<string,mixed> $body
     * @return array{0: list<string>, 1: string, 2: array<string,string>|null} the packages, the hand-over target or '', and a pre-release's requirements
     */
    protected function coreUpdate(array $packages, array $body): array
    {
        $lockPath = $this->paths->base.'/composer.lock';
        $check = $this->updates->current($lockPath);
        $prerelease = filter_var(Arr::get($body, 'prerelease', false), FILTER_VALIDATE_BOOL);
        $core = $prerelease ? ($check['corePrerelease'] ?? null) : ($check['updates']['flarum/core'] ?? null);
        $target = is_array($core) ? (string) ($core['to'] ?? '') : '';
        $lock = array_values((array) (StateFile::read($lockPath)['packages'] ?? []));

        // A saved pre-release the forum has already reached (or passed) is not a target.
        if ($prerelease && $target !== '' && version_compare(ltrim($target, 'vV'), ltrim(CoreUpgrade::installedCore($lock), 'vV'), '<=')) {
            $target = '';
        }

        if ($target === '') {
            if ($prerelease) {
                throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.start.no_prerelease'), 'nothing_to_update');
            }

            return [$packages, '', null];
        }

        $packages = array_values(array_unique(array_merge($packages, array_keys(CoreUpgrade::conflicting($lock, (array) ($core['conflict'] ?? []))))));

        // A new minor takes Flarum's own extensions along: required as `*`, nothing else moves them (Plan\CoreUpgrade::bundled).
        // A new minor takes along, and pins to it, the ones the check saw released at the target. A check saved by an
        // older Millwright never recorded that: the update would leave them behind (2.1.0-beta.5 rehearsal), so it waits for a new one.
        $bundled = [];

        if (CoreUpgrade::minorLine($target) !== CoreUpgrade::minorLine(CoreUpgrade::installedCore($lock))) {
            if (! is_array($core['releasedWith'] ?? null)) {
                throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.start.check_first', ['version' => $target]), 'check_first');
            }

            $bundled = CoreUpgrade::bundled($lock, array_values(array_map('strval', $core['releasedWith'])));
        }

        $packages = array_values(array_unique(array_merge($packages, $bundled)));
        $handOver = filter_var(Arr::get($body, 'handOver', false), FILTER_VALIDATE_BOOL) && HandOver::due($lock, $target) ? $target : '';

        if ($handOver !== '') {
            $packages = array_values(array_unique(array_merge($packages, [HandOver::EXTENSION_MANAGER, HandOver::MILLWRIGHT])));
        }

        return [$packages, $handOver, $prerelease ? CorePrerelease::requirements(StateFile::read($this->paths->base.'/composer.json'), $target, $packages, $bundled) : null];
    }

    /**
     * The hand-over by itself, for a forum already on Flarum 2.1 or newer:
     * the same run as inside "Update Flarum", at the version installed. Only
     * when this site's own lock says it is due, whatever the request names.
     *
     * @return array{0: list<string>, 1: string} the packages and the hand-over target
     */
    protected function handOverAlone(): array
    {
        $installed = HandOver::dueNow(array_values((array) (StateFile::read($this->paths->base.'/composer.lock')['packages'] ?? [])));

        if ($installed === null) {
            throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.start.no_hand_over'), 'nothing_to_hand_over');
        }

        return [[HandOver::EXTENSION_MANAGER, HandOver::MILLWRIGHT], $installed];
    }

    /**
     * Which requirements this run may raise, and to what.
     *
     * The browser asks WHETHER to raise a pin. It never says to WHAT.
     *
     * The target comes from this site's own update check, so the only version a
     * requirement can be moved to is the one the admin was actually shown on the
     * card. A version taken from the request body would be an arbitrary string
     * from a client written straight into composer.json — a short walk to a
     * downgrade, or to a package nobody chose.
     *
     * And only where the requirement keeps the update out (Plan\Repin::raise).
     *
     * @param list<string> $packages
     * @param array<string,mixed> $body
     * @return array<string,string>
     */
    protected function repinFor(array $packages, array $body, string $mode): array
    {
        if ($mode !== 'update' || ! filter_var(Arr::get($body, 'repin', false), FILTER_VALIDATE_BOOL)) {
            return [];
        }

        /*
         * The rules themselves live in Plan\Repin, because the console can
         * raise a pin too and the two must never be allowed to disagree about
         * what is allowed. What stays here is the question of PERMISSION: the
         * browser asks WHETHER, and never to what.
         */
        return $this->repin->targetsFor($packages);
    }
}
