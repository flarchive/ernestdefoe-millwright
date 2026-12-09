<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Journal;
use ErnestDefoe\Millwright\Apply\Rollback;
use ErnestDefoe\Millwright\Apply\Tree;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The safety case. If these fail, Millwright has no reason to exist.
 *
 * The claim being tested: kill an update at ANY point and the site is still intact, and can still be put back
 * exactly as it was. Not "usually recoverable with ssh" — recoverable by
 * replaying a file.
 *
 * Each case kills a real subprocess with SIGKILL at a named step. An exception
 * would be a weaker test: it unwinds the stack and runs destructors, which a
 * host killing an overrunning request does not.
 */
class CrashRecoveryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/millwright-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->root);
    }

    /**
     * Every step an apply passes through. Killing at each one covers the whole
     * sequence: before anything is touched, after the old version is stashed but
     * before the new one lands (the only moment the package is absent), after it
     * lands but before the journal says so, and after the record is complete.
     */
    public static function killPoints(): array
    {
        return [
            'before any filesystem change' => ['journalled'],
            'old version stashed, new one not yet in place' => ['stashed'],
            'new version in place, journal not yet marked done' => ['installed'],
            'change fully recorded' => ['completed'],
        ];
    }

    #[DataProvider('killPoints')]
    public function test_an_apply_killed_at_any_step_rolls_back_to_exactly_the_original_tree(string $killAt): void
    {
        $this->seedVendor(['acme/widget' => 'OLD widget v1', 'acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);

        $before = $this->snapshot($this->dir('vendor'));

        $exit = $this->runApply([
            (new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray(),
        ], $killAt);

        $this->assertNotSame(0, $exit, 'the harness was supposed to be killed, not to finish');

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame(
            $before,
            $this->snapshot($this->dir('vendor')),
            "rollback after a kill at '$killAt' did not restore the original tree"
        );
    }

    #[DataProvider('killPoints')]
    public function test_an_added_package_killed_at_any_step_is_rolled_back_out(string $killAt): void
    {
        $this->seedVendor(['acme/gadget' => 'gadget v1']);
        $this->seedStaging(['acme/newthing' => 'brand new']);

        $before = $this->snapshot($this->dir('vendor'));

        $this->runApply([
            (new Change(Change::ADD, 'acme/newthing', null, '1.0.0'))->toArray(),
        ], $killAt);

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame(
            $before,
            $this->snapshot($this->dir('vendor')),
            "rollback after a kill at '$killAt' left the added package behind"
        );
    }

    /** A put-back's copy into vendor/ is whole once it carries the marker; what is left of its source in the trash is not. */
    public function test_a_put_back_resumed_after_a_cross_filesystem_copy_keeps_the_whole_copy(): void
    {
        $root = $this->root;
        mkdir("$root/vendor/acme", 0775, true);
        mkdir("$root/trash", 0775, true);
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), "$root/journal.jsonl");
        $journal->complete($journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]));

        // The copy into vendor/ is whole; the process died while deleting the trash source.
        $live = "$root/vendor/acme/p";
        $stash = "$root/trash/".$change->trashName();
        mkdir($live, 0775, true);
        foreach (['a.php', 'b.php', 'c.php'] as $f) {
            file_put_contents("$live/$f", "old $f");
        }
        touch("$live/".Tree::COPIED);
        mkdir($stash, 0775, true);
        file_put_contents("$stash/c.php", 'old c.php');

        (new Rollback(EnglishTranslator::make(), "$root/vendor", "$root/trash", $journal))->run();

        $this->assertSame(['a.php', 'b.php', 'c.php'], array_values(array_diff(scandir($live) ?: [], ['.', '..'])));
        $this->assertDirectoryDoesNotExist($stash, 'what was left of the source is deleted, as the move would have');
    }

    /** The marker names the copy's source: a new version still finishing its own move in is not the put-back's copy. */
    public function test_a_put_back_never_takes_a_forward_copy_for_its_own(): void
    {
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        $this->writeTree($this->dir('trash').'/acme+widget@1.0.0', 'OLD widget v1');
        $change = new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0');
        $journal = $this->journal();
        $journal->complete($journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]));

        // The new version copied in across filesystems, killed while deleting staging.
        $this->seedVendor(['acme/widget' => 'NEW widget v2']);
        unlink($this->dir('staging').'/acme/widget/file.txt');
        file_put_contents($this->dir('vendor').'/acme/widget/'.Tree::COPIED, Tree::source($this->dir('staging').'/acme/widget'));

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $journal))->run();

        $this->assertSame('OLD widget v1', $this->read('vendor/acme/widget/file.txt'), 'the old version was deleted as if it were the half-moved source');
    }

    public function test_a_completed_apply_actually_changed_the_tree(): void
    {
        // The counterpart to the tests above: prove the thing does its job when
        // it is not interrupted, or they would all pass on a no-op.
        $this->seedVendor(['acme/widget' => 'OLD widget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);

        $exit = $this->runApply([
            (new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray(),
        ], 'never');

        $this->assertSame(0, $exit);
        $this->assertSame('NEW widget v2', $this->read('vendor/acme/widget/file.txt'));
        $this->assertNotSame([], $this->journal()->entries());
        $this->assertSame([], $this->journal()->interrupted());
    }

    public function test_rollback_after_a_finished_apply_returns_the_old_version(): void
    {
        $this->seedVendor(['acme/widget' => 'OLD widget v1']);
        $this->seedStaging(['acme/widget' => 'NEW widget v2']);
        $before = $this->snapshot($this->dir('vendor'));

        $this->runApply([
            (new Change(Change::REPLACE, 'acme/widget', '1.0.0', '2.0.0'))->toArray(),
        ], 'never');

        $this->assertSame('NEW widget v2', $this->read('vendor/acme/widget/file.txt'));

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    public function test_a_kill_partway_through_a_multi_package_apply_rolls_back_all_of_it(): void
    {
        // The realistic shape of a core update: several packages, and the
        // process dies in the middle of the run rather than the middle of a step.
        $this->seedVendor([
            'acme/one' => 'one v1',
            'acme/two' => 'two v1',
            'acme/three' => 'three v1',
        ]);
        $this->seedStaging([
            'acme/one' => 'one v2',
            'acme/two' => 'two v2',
            'acme/three' => 'three v2',
        ]);

        $before = $this->snapshot($this->dir('vendor'));

        // Killed at the second package's stash — one change fully done, one
        // half done, one never started.
        $this->runApply([
            (new Change(Change::REPLACE, 'acme/one', '1', '2'))->toArray(),
            (new Change(Change::REPLACE, 'acme/two', '1', '2'))->toArray(),
            (new Change(Change::REPLACE, 'acme/three', '1', '2'))->toArray(),
        ], 'stashed', killOnPackage: 'acme/two');

        (new Rollback(EnglishTranslator::make(), $this->dir('vendor'), $this->dir('trash'), $this->journal()))->run();

        $this->assertSame($before, $this->snapshot($this->dir('vendor')));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function runApply(array $changes, string $killAt, ?string $killOnPackage = null): int
    {
        $harness = __DIR__.'/../fixtures/crash-apply.php';

        // `exec` so the shell replaces itself with PHP rather than supervising
        // it — otherwise it reports every SIGKILL as "Killed: 9" on the test
        // runner's stderr and buries real failures in noise.
        $cmd = sprintf(
            'exec php %s %s %s %s %s %s %s %s 2>/dev/null',
            escapeshellarg($harness),
            escapeshellarg($this->dir('vendor')),
            escapeshellarg($this->dir('staging')),
            escapeshellarg($this->dir('trash')),
            escapeshellarg($this->dir('journal.jsonl')),
            escapeshellarg(json_encode($changes)),
            escapeshellarg($killAt),
            escapeshellarg((string) $killOnPackage)
        );

        exec($cmd, $out, $exit);

        return $exit;
    }

    private function journal(): Journal
    {
        return new Journal(EnglishTranslator::make(), $this->dir('journal.jsonl'));
    }

    private function dir(string $name): string
    {
        return $this->root.'/'.$name;
    }

    /** @param array<string,string> $packages */
    private function seedVendor(array $packages): void
    {
        foreach ($packages as $name => $content) {
            $this->writeTree($this->dir('vendor').'/'.$name, $content);
        }
    }

    /** @param array<string,string> $packages */
    private function seedStaging(array $packages): void
    {
        foreach ($packages as $name => $content) {
            $this->writeTree($this->dir('staging').'/'.$name, $content);
        }
    }

    private function writeTree(string $dir, string $content): void
    {
        mkdir($dir.'/src', 0775, true);
        file_put_contents($dir.'/file.txt', $content);
        file_put_contents($dir.'/src/Deep.php', "<?php // $content");
    }

    private function read(string $relative): string
    {
        return trim((string) @file_get_contents($this->root.'/'.$relative));
    }

    /**
     * Path => content for every file under a directory, sorted.
     *
     * Comparing this before and after is the strongest available statement of
     * "the tree is exactly as it was" — not merely that the right directories
     * exist, but that nothing inside them changed.
     *
     * @return array<string,string>
     */
    private function snapshot(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($items as $item) {
            if ($item->isFile()) {
                $rel = substr($item->getPathname(), strlen($dir) + 1);
                $files[$rel] = (string) file_get_contents($item->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    private function rmrf(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    /**
     * 2.1.0-beta.1 to 3 wrote an empty copy marker on forward copies from
     * staging. Killed while deleting staging, the new version in vendor/
     * carries one; a put-back must not read it as a finished copy of the stash.
     */
    public function test_a_put_back_over_a_beta_forward_copy_keeps_the_old_version(): void
    {
        mkdir($this->root.'/vendor/acme', 0775, true);
        mkdir($this->root.'/trash', 0775, true);
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), $this->root.'/journal.jsonl');
        $journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]);

        $stash = $this->root.'/trash/'.$change->trashName();
        mkdir($stash, 0775, true);
        file_put_contents("$stash/a.php", 'old a.php');
        $live = $this->root.'/vendor/acme/p';
        mkdir($live, 0775, true);
        file_put_contents("$live/a.php", 'new a.php');
        file_put_contents("$live/".Tree::COPIED, '');

        (new Rollback(EnglishTranslator::make(), $this->root.'/vendor', $this->root.'/trash', $journal))->run();

        $this->assertSame('old a.php', @file_get_contents("$live/a.php"), 'the put-back deleted the only old copy and kept the new version');
    }

    /**
     * The other case a marker naming nothing can mean: a beta put-back copied
     * the stash in across filesystems and was killed deleting it. What is left
     * of the stash matches the live copy, so the live copy is kept.
     */
    public function test_a_put_back_over_a_beta_copy_of_the_stash_keeps_the_whole_copy(): void
    {
        mkdir($this->root.'/vendor/acme', 0775, true);
        mkdir($this->root.'/trash', 0775, true);
        $change = new Change(Change::REPLACE, 'acme/p', '1.0.0', '2.0.0');
        $journal = new Journal(EnglishTranslator::make(), $this->root.'/journal.jsonl');
        $journal->begin(['change' => $change->toArray(), 'trash' => $change->trashName()]);

        $stash = $this->root.'/trash/'.$change->trashName();
        mkdir($stash, 0775, true);
        file_put_contents("$stash/a.php", 'old a.php');
        $live = $this->root.'/vendor/acme/p';
        mkdir($live, 0775, true);
        file_put_contents("$live/a.php", 'old a.php');
        file_put_contents("$live/b.php", 'old b.php');
        file_put_contents("$live/".Tree::COPIED, '');

        (new Rollback(EnglishTranslator::make(), $this->root.'/vendor', $this->root.'/trash', $journal))->run();

        $this->assertSame('old b.php', @file_get_contents("$live/b.php"), 'the half-deleted stash was installed over the whole copy');
        $this->assertDirectoryDoesNotExist($stash);
        $this->assertFileDoesNotExist("$live/".Tree::COPIED);
    }
}
