<?php

namespace ErnestDefoe\Millwright\Apply;

use ErnestDefoe\Millwright\Host\Opcache;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use ErnestDefoe\Millwright\Work\FlarumCommand;
use ErnestDefoe\Millwright\Work\Forum;
use ErnestDefoe\Millwright\Work\InstalledRecord;
use ErnestDefoe\Millwright\Work\MigrationLedger;
use ErnestDefoe\Millwright\Work\StaleCache;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * Put everything back the way it was, once, in one place.
 *
 * Extracted because there are now TWO callers — the admin pressing the
 * button, and the run undoing itself when the site stops answering — and two
 * copies of "put it back" is the last thing this extension should have. The
 * subtle half is not moving the files: it is reconciling Composer's record
 * afterwards, and a second copy that forgot to would leave a site that looks
 * fine and carries a phantom package which is fatal to enable, months later,
 * with nothing pointing back here.
 */
class Restore
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Forum $forum,
        protected string $vendorPath,
        protected string $basePath,
        protected string $workDirRoot,
        protected string $trashPath,
        protected Journal $journal,
        protected ComposerRunner $composer,
        protected string $storagePath = '',
    ) {
    }

    /** Is there anything saved to put back? */
    public function possible(): bool
    {
        return $this->journal->exists() || is_file($this->workDirRoot.'/composer.lock.before');
    }

    /**
     * `install`, not `dump-autoload`. Moving the files back leaves
     * vendor/composer/installed.json still claiming a package whose
     * directory is gone, and dump-autoload regenerates the autoloader
     * FROM that record — it faithfully rebuilds the wrong thing.
     *
     * A subprocess where the host allows, so no Flarum boots inside the
     * process that has just moved its files out from under it. In-process
     * otherwise: Composer's classes are not loaded by Flarum's boot, so
     * they come from the restored files.
     *
     * @param \Closure():void|null $beforeFiles called once the database check has passed and
     *        just before the first file moves: a refusal never reaches it
     * @return array{undone: list<string>, note: ?string}
     */
    public function run(?\Closure $beforeFiles = null): array
    {
        /*
         * The database is checked first — refusing, changing nothing, when any
         * migration cannot be reversed — and the version Flarum records goes
         * back. The reversal itself waits for the next request, booted from
         * the restored code. See MigrationLedger.
         */
        $ledger = new MigrationLedger($this->translator, $this->workDirRoot);
        $pending = $ledger->prepare($this->forum, $this->vendorPath);

        if ($beforeFiles !== null) {
            $beforeFiles();
        }

        $refreshed = false;
        $guarded = $this->guard();

        try {
            $undone = array_merge($pending ? [$this->translator->trans('ernestdefoe-millwright.api.restore.migrations_queued')] : [], (new Rollback(
                $this->translator,
                $this->vendorPath,
                $this->trashPath,
                $this->journal,
                $this->basePath,
                $this->workDirRoot
            ))->run());

            $note = null;

            if ($undone !== []) {
                $note = $this->rebuildRecord($undone);
            }

            if ($guarded) {
                $this->unguard();
                $guarded = false;
            }

            if ($undone !== [] && $note === null) {
                $note = $this->refresh($undone);
                $refreshed = $note === null && is_file($this->basePath.'/flarum');
            }
        } finally {
            /*
             * The web server's compiled code, whatever happened above — and
             * above all when something failed after files had moved. Without
             * it, Flarum-in-a-box (2026-10-07) kept serving the newer version's
             * extend.php after the files were put back, and on edonline
             * (2026-12-08) an undo that died halfway left the newer service
             * provider compiled: every page failed to boot on a class the
             * restored version never had, until opcache re-read the file.
             */
            $cache = (new Opcache($this->translator))->clear();

            if ($guarded) {
                $this->unguard();
            }
        }

        if ($refreshed) {
            $undone[] = $cache['why'];
        }

        return ['undone' => $undone, 'note' => $note];
    }

    /**
     * Requests wait while the files go back, as they do while a swap moves them.
     *
     * Between the first package put back and Composer's rebuild, vendor/ is
     * behind the class map: a package whose new version renamed a namespace
     * fails to boot, and so does every page. An undo with no guard answered
     * 500s for seconds (env matrix, 2026-12-08). The marker sends requests to
     * "being updated" instead, and a process killed mid-way leaves it for the
     * next request to finish the put-back (Run\Unfinished).
     *
     * Only when nothing guards the tree already: the core bridge's own
     * put-back runs inside its swap's guard, which its swap takes down.
     *
     * @return bool whether this raised the guard
     */
    protected function guard(): bool
    {
        if ($this->storagePath === '' || Swapping::present($this->vendorPath)) {
            return false;
        }

        $plan = [];
        foreach ($this->journal->entries() as $entry) {
            if (isset($entry['change'])) {
                $plan[] = Change::fromArray((array) $entry['change']);
            }
        }

        if ($plan === []) {
            return false;   // only the manifests go back: nothing moves under a request
        }

        Swapping::begin($this->translator, $this->vendorPath, $this->storagePath, basename($this->workDirRoot), Swapping::BACK);
        (new Swapper($this->translator, new Applier($this->translator, $this->vendorPath, $this->workDirRoot.'/staging', $this->trashPath, $this->journal), $this->journal, $this->vendorPath))->guard($plan);

        return true;
    }

    /**
     * Once Composer's record matches the tree again. The compiled class map
     * goes first: an FPM worker still holding the newer one would answer
     * "class not found" the moment the marker is gone.
     */
    protected function unguard(): void
    {
        Opcache::forgetTree(rtrim($this->vendorPath, '/').'/composer');
        @unlink(rtrim($this->vendorPath, '/').'/'.Swapper::EARLY_COPY);
        Swapping::end($this->translator, $this->vendorPath);
    }

    /**
     * Composer's record and class map for the tree just put back: the note
     * when neither Composer nor the copy taken before the swap could do it.
     *
     * @param list<string> $undone appended to as each one succeeds
     */
    protected function rebuildRecord(array &$undone): ?string
    {
        $note = null;

        try {
            // Record first, or `install` re-extracts the packages just
            // put back — with a Composer that lives in this same vendor/,
            // which is how an update took wowcraft.online down. Synced
            // from the restored lock, install only rebuilds the autoloader.
            (new InstalledRecord($this->translator, $this->basePath, $this->workDirRoot))->syncFromLock();

            $result = $this->composer->run(['install', '--no-scripts']);

            if ($result['code'] === 0) {
                $undone[] = $this->translator->trans('ernestdefoe-millwright.api.restore.record_put_back');
            } else {
                $note = $this->translator->trans('ernestdefoe-millwright.api.restore.record_failed');
            }
        } catch (Throwable $e) {
            $note = $this->translator->trans('ernestdefoe-millwright.api.restore.composer_failed', ['error' => $e->getMessage()]);
        }

        // Composer could not rebuild: the copy taken before the swap describes exactly the restored tree.
        if ($note !== null && AutoloaderCopy::putBack($this->vendorPath, $this->workDirRoot)) {
            $undone[] = $this->translator->trans('ernestdefoe-millwright.api.restore.record_from_copy');
            $note = null;
        }

        return $note;
    }

    /**
     * Make the forum SERVE what was just put back.
     *
     * Putting the files back is not the same as undoing the update. The
     * update's last phase published the new version's assets and rebuilt the
     * caches from it, and none of that lives in vendor/. Proved on the demo
     * forum: after rolling fof/polls back from rc.4 to rc.3, vendor and the
     * lock said rc.3 and public/assets/forum.js was still rc.4's code — the
     * browser running one version's JavaScript against the other's PHP, which
     * is the exact mismatch an update finishes by preventing.
     *
     * Same commands, same order, same runner as the update's finish.
     *
     * In-process, the formatter is FORGOTTEN, not rebuilt. This request
     * booted the version being rolled back, so building the formatter
     * here would bake that version's extenders into the cache the older
     * code then renders with. Forgotten, the next request — running the
     * restored code — builds it from the right ones. Publishing assets and
     * clearing caches only copy and delete files, so they are safe here.
     *
     * @param list<string> $undone appended to as each one succeeds
     */
    protected function refresh(array &$undone): ?string
    {
        if (! is_file($this->basePath.'/flarum')) {
            return null;   // not a forum (the tests' trees)
        }

        // A root-owned cache would fail cache:clear below; see StaleCache.
        $setAside = StaleCache::describe(StaleCache::setAside($this->storagePath), $this->translator);
        if ($setAside !== '') {
            $undone[] = $setAside;
        }

        $flarum = new FlarumCommand($this->translator, $this->basePath, $this->composer, $this->forum->container);
        $inProcess = ! $this->composer->processes();
        $commands = [
            ['assets:publish', []],
            ['cache:clear', []],
            ['millwright:repair-formatter', $inProcess ? ['--flush-only' => true] : []],
            // Or the browser keeps the undone version's JavaScript and strings.
            ['millwright:rebuild-assets', $inProcess ? ['--mark-dirty' => true] : []],
        ];

        foreach ($commands as [$command, $options]) {
            try {
                $result = $flarum->run($command, $options);
            } catch (Throwable $e) {
                $result = ['code' => 1, 'output' => $e->getMessage()];
            }

            if ($result['code'] !== 0) {
                return $this->translator->trans('ernestdefoe-millwright.api.restore.command_failed', ['command' => $command])
                    ."\n".FlarumCommand::excerpt($result['output']);
            }
        }

        $undone[] = $this->translator->trans('ernestdefoe-millwright.api.restore.assets_rebuilt');

        // And the web server's compiled code, as an update's finish does: run() clears it.
        return null;
    }
}
