<?php

namespace ErnestDefoe\Millwright\Api\Controller;

use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Plan\CoreOverrides;
use ErnestDefoe\Millwright\Plan\CoreSubclasses;
use ErnestDefoe\Millwright\Plan\CoreUpgrade;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Extension\Extension;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Application;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Flarum itself: what version is here, what version exists, and what upgrading
 * would mean for the extensions installed.
 *
 * A read that changes nothing, asked before anything is pressed. Updating
 * core is the one operation where the blast radius is the whole forum, and
 * "try it and read the constraint error" names packages, not extensions, at the
 * end of a long wait.
 */
class CoreController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected Application $app,
        protected UpdateCheck $updates,
        protected ExtensionManager $extensions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $current = ltrim($this->app->version(), 'v');
        $target = trim((string) ($request->getQueryParams()['target'] ?? ''));

        $lock = StateFile::read($this->paths->base.'/composer.lock');
        $packages = array_values((array) ($lock['packages'] ?? []));

        if ($packages === []) {
            throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.core.no_lock'), 'missing_lock_file', 500);
        }

        if ($target === '') {
            /*
             * No target means no pre-flight. Answering "would my extensions
             * survive?" against a version nobody has named would be answering a
             * question nobody asked, at the cost of a Packagist call per
             * extension that fails the cheap test.
             */
            return new JsonResponse([
                'current' => $current,
                'newest' => $newest = $this->newestCore(),
                'prerelease' => $this->prerelease($current, $newest),
                'preflight' => null,
                'handOverNow' => $this->handOverNow($packages),
            ]);
        }

        /*
         * The cheap pass only. Rows the lock cannot clear come back in
         * `pending`, and the screen asks about those through /discover/compat in
         * capped batches — the endpoint that already caches, already validates
         * package names, and already limits how many outbound calls one request
         * can cause.
         *
         * Doing it here took 28 seconds against this dev forum's 58 extensions.
         */
        $newest = $this->newestCore();
        $conflict = [];

        // What the target refuses, from whichever of the two offers it is.
        foreach ([$newest, $this->prerelease($current, $newest)] as $offer) {
            if (ltrim((string) ($offer['to'] ?? ''), 'vV') === ltrim($target, 'vV')) {
                $conflict = (array) ($offer['conflict'] ?? []);
            }
        }

        $preflight = (new CoreUpgrade())->preflight($packages, $target, $conflict);

        // From 2.1, Flarum's Extension Manager takes over from Millwright, in this same update (see Plan\HandOver).
        $preflight['handOver'] = HandOver::due($packages, $target);

        // Extensions that replace part of Flarum: their `require` can say yes and still be wrong.
        $preflight['overrides'] = (new CoreOverrides())->find($packages, $this->paths->vendor);

        // Enabled extensions that subclass Flarum's own classes: named here, and checked against the new Flarum
        // before its files go in (ComposerSteps::refuseBrokenSubclasses; irmmr/flarum-ext-rtl on 2.1).
        $preflight['subclasses'] = array_values(array_filter(
            CoreSubclasses::find($packages, $this->paths->vendor, $this->paths->vendor.'/flarum/core/src'),
            fn (array $s) => $this->extensions->isEnabled(Extension::nameToId($s['package']))
        ));

        return new JsonResponse([
            'current' => $current,
            'newest' => $newest,
            'preflight' => $preflight,
            'handOverNow' => $this->handOverNow($packages),
        ]);
    }

    /**
     * Already on Flarum 2.1 with Millwright still here (Flarum updated by hand,
     * or beside Flarum 2.0's Extension Manager): the hand-over is offered on
     * its own, since no Flarum update is left to carry it.
     *
     * @param list<array<string,mixed>> $packages
     */
    protected function handOverNow(array $packages): bool
    {
        return HandOver::dueNow($packages) !== null;
    }

    /**
     * The newest core the cheap nightly check knows about.
     *
     * Read from that check's cache rather than asked fresh. This endpoint is
     * opened by somebody browsing a settings page, and making it reach Packagist
     * on every page view would put an outbound call on a page load — the kind of
     * thing that is invisible until the day Packagist is slow and every admin
     * page hangs with it.
     */
    protected function newestCore(): ?array
    {
        /*
         * Measured against what is installed, as the extension cards are.
         * The raw saved check still listed rc.8 → 2.0.0 after core had moved,
         * so the panel read "This forum runs Flarum 2.0.0" above "Update
         * Flarum to v2.0.0" until the next check (ClaudiusH, 2026-10-09).
         */
        $updates = $this->updates
            ->current($this->paths->base.'/composer.lock')['updates'] ?? [];

        return $updates['flarum/core'] ?? null;
    }

    /**
     * The newest Flarum beta or RC the check found (UpdateCheck, Plan\CorePrerelease), offered beside
     * the stable release as its own button, while it is newer than what runs here and than that release.
     *
     * @param array<string,mixed>|null $newest
     * @return array<string,mixed>|null
     */
    protected function prerelease(string $current, ?array $newest): ?array
    {
        $offer = $this->updates->cached()['corePrerelease'] ?? null;
        $to = is_array($offer) ? ltrim((string) ($offer['to'] ?? ''), 'vV') : '';

        foreach ([$current, (string) ($newest['to'] ?? '')] as $above) {
            if ($to === '' || ($above !== '' && version_compare($to, ltrim($above, 'vV'), '<='))) {
                return null;
            }
        }

        return ['from' => $current] + $offer;
    }
}
