<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Journal;
use ErnestDefoe\Millwright\Apply\Restore;
use ErnestDefoe\Millwright\Apply\Swapping;
use ErnestDefoe\Millwright\MillwrightServiceProvider;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\StepJob;
use ErnestDefoe\Millwright\Run\StepRunner;
use ErnestDefoe\Millwright\Run\Steps;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Tests\unit\Fakes;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use Illuminate\Contracts\Queue\Queue;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Edonline, 2026-12-08: Millwright 1.25.12 updated itself to 1.26.0 in a batch.
 * Its queue worker swapped the files, carried on into Finishing up with the old
 * classes in memory, read FlarumCommand from disk as 1.26.0's, and failed on
 * the new constructor ("3 passed and exactly 4 expected"). The undo that
 * followed, run by 1.26.0, put 1.25.12 back, then reached for its own
 * AutoloaderCopy (not in 1.25.12), died before clearing the compiled code, and
 * no page booted for a minute.
 */
class OlderDriverTest extends TestCase
{
    private string $dir;

    private ?int $loadedAs;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-older-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/runs', 0775, true);
        $this->loadedAs = $this->loaded()->getValue();
    }

    protected function tearDown(): void
    {
        $this->loaded()->setValue(null, $this->loadedAs);
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_the_code_counts_as_replaced_once_the_service_provider_file_is_another_file(): void
    {
        $file = (new \ReflectionClass(MillwrightServiceProvider::class))->getFileName();

        $this->loaded()->setValue(null, null);
        $this->assertFalse(MillwrightServiceProvider::codeReplaced(), 'a process that never registered it has nothing to compare');

        $this->loaded()->setValue(null, fileinode($file));
        $this->assertFalse(MillwrightServiceProvider::codeReplaced());

        $this->loaded()->setValue(null, fileinode($file) + 1);
        $this->assertTrue(MillwrightServiceProvider::codeReplaced());
    }

    /** The worker that swapped Millwright for another version stops and queues nothing; the page and visitors carry on. */
    public function test_a_queue_worker_stops_once_millwright_was_replaced_under_it(): void
    {
        $this->loaded()->setValue(null, fileinode((new \ReflectionClass(MillwrightServiceProvider::class))->getFileName()) + 1);

        $runner = $this->createMock(StepRunner::class);
        $runner->expects($this->never())->method('step');
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->never())->method('push');

        (new StepJob('r1'))->handle($runner, $this->createMock(RunStore::class), $queue);
    }

    /** What the older worker could not finish, this version finishes: once, from that phase's first step. */
    public function test_a_self_update_that_failed_while_finishing_up_is_started_again_once(): void
    {
        [$runner, $store] = $this->failedAtFinalise('r1', 'ernestdefoe/millwright');

        $this->assertTrue($runner->retryFinaliseOnce('r1'));

        $run = $store->load('r1');
        $this->assertSame(Run::RUNNING, $run->state);
        $this->assertSame('finalise', $run->phase);
        $this->assertSame(0, $run->index);
        $this->assertNull($run->error);
        $this->assertStringContainsString('3 passed', (string) $run->log[count($run->log) - 1]);

        // Failing there again is a real failure: never a second retry.
        $store->save($run->failed('again', 'finalise → migrations', time(), 'failed again'));
        $this->assertFalse($runner->retryFinaliseOnce('r1'));
        $this->assertSame(Run::FAILED, $store->load('r1')->state);
    }

    /** An undo that died before recording itself leaves the run failed over the put-back tree: never finished forwards. */
    public function test_a_self_update_whose_files_were_put_back_is_left_failed(): void
    {
        [$runner, $store] = $this->failedAtFinalise('r1', 'ernestdefoe/millwright');
        $runner->installed = 'v1.0.0';

        $this->assertFalse($runner->retryFinaliseOnce('r1'));
        $this->assertSame(Run::FAILED, $store->load('r1')->state);
    }

    public function test_an_update_that_did_not_replace_millwright_is_left_failed(): void
    {
        [$runner, $store] = $this->failedAtFinalise('r1', 'fof/polls');

        $this->assertFalse($runner->retryFinaliseOnce('r1'));
        $this->assertSame(Run::FAILED, $store->load('r1')->state);
    }

    public function test_a_failure_before_finishing_up_is_left_failed(): void
    {
        [$runner, $store] = $this->failedAtFinalise('r1', 'ernestdefoe/millwright', 'apply');

        $this->assertFalse($runner->retryFinaliseOnce('r1'));
        $this->assertSame(Run::FAILED, $store->load('r1')->state);
    }

    /** Wired: the undo loads Millwright's classes before it puts Millwright back, and clears the compiled code whatever happens. */
    public function test_the_undo_loads_its_classes_first_and_always_clears_the_compiled_code(): void
    {
        $rollback = (string) file_get_contents(dirname(__DIR__, 2).'/src/Apply/Rollback.php');
        $restore = (string) file_get_contents(dirname(__DIR__, 2).'/src/Apply/Restore.php');

        $this->assertMatchesRegularExpression('/=== Swapper::OWN_PACKAGE\) \{\s*SwapFinisher::preload\(\);[\s\S]*foreach \(array_reverse\(\$entries\)/', $rollback);
        $this->assertMatchesRegularExpression('/\} finally \{[\s\S]*\(new Opcache\(\$this->translator\)\)->clear\(\);/', $restore);
        $this->assertMatchesRegularExpression('/Tree::move\(\$stash, \$live\)[\s\S]*Opcache::forgetTree\(\$live\);/', $rollback);
    }

    /** An undo holds requests while files move, as a swap does, and lets them through once Composer's record matches the tree. */
    public function test_an_undo_holds_requests_while_files_move_and_lets_them_through_after(): void
    {
        $base = $this->dir.'/project';
        $vendor = $base.'/vendor';
        $work = $this->dir.'/storage/millwright/runs/r1';
        mkdir($vendor.'/acme/widget', 0775, true);
        mkdir($vendor.'/composer', 0775, true);
        mkdir($work.'/trash/acme+widget@1.0.0', 0775, true);
        file_put_contents($vendor.'/acme/widget/v.txt', '1.1.0');
        file_put_contents($work.'/trash/acme+widget@1.0.0/v.txt', '1.0.0');
        file_put_contents($base.'/composer.lock', '{"packages":[]}');
        file_put_contents($work.'/journal.jsonl', json_encode(['seq' => 1, 'state' => 'begun', 'change' => ['op' => 'replace', 'package' => 'acme/widget', 'from' => '1.0.0', 'to' => '1.1.0'], 'trash' => 'acme+widget@1.0.0'])."\n".json_encode(['seq' => 1, 'state' => 'done'])."\n");

        $during = null;
        $composer = $this->createMock(ComposerRunner::class);
        $composer->method('processes')->willReturn(true);
        $composer->method('run')->willReturnCallback(function () use (&$during, $vendor): array {
            $during = Swapping::read($vendor)['direction'] ?? 'none';

            return ['code' => 0, 'output' => ''];
        });

        $db = Fakes::db(['settings', 'migrations']);
        $db->getSchemaBuilder()->create('settings', function ($table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
        $restore = new Restore(EnglishTranslator::make(), Fakes::forum($db), $vendor, $base, $work, $work.'/trash', new Journal(EnglishTranslator::make(), $work.'/journal.jsonl'), $composer, $this->dir.'/storage');

        $result = $restore->run();

        $this->assertSame('1.0.0', file_get_contents($vendor.'/acme/widget/v.txt'));
        $this->assertSame(Swapping::BACK, $during, 'requests were not held while the record did not match the tree');
        $this->assertFalse(Swapping::present($vendor), 'the guard stayed up after the undo');
        $this->assertNull($result['note']);
    }

    /** A run an older release started (it never moves the pointer) is still the latest, and the one retried. */
    public function test_a_run_started_by_an_older_release_is_the_latest_even_though_the_pointer_names_another(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->dir.'/runs');
        $store->save(Run::start('r20261209-001420-aaaaaa', 1000)->rolledBack(1001, 'Rolled back'));
        // As 1.25.12 writes it: the record alone.
        file_put_contents($this->dir.'/runs/r20261209-001548-bbbbbb.json', json_encode(Run::start('r20261209-001548-bbbbbb', 2000)->toArray()));

        $this->assertSame('r20261209-001548-bbbbbb', $store->latest()?->id);
    }

    /** @return array{StepRunner, RunStore} */
    private function failedAtFinalise(string $id, string $package, string $phase = 'finalise'): array
    {
        $store = new RunStore(EnglishTranslator::make(), $this->dir.'/runs');
        $run = Run::start($id, time())->enteredPhase($phase, time())->withItems(['register', 'migrations'], time());
        $store->save($run->failed(
            'Too few arguments to function ErnestDefoe\Millwright\Work\FlarumCommand::__construct(), 3 passed and exactly 4 expected',
            "$phase → migrations",
            time(),
            'Failed during finalise'
        ));
        mkdir($this->dir.'/runs/'.$id, 0775, true);
        file_put_contents($this->dir.'/runs/'.$id.'/plan.json', json_encode(['changes' => [['op' => 'replace', 'package' => $package, 'from' => '1.0.0', 'to' => '1.1.0']]]));

        return [new InstalledAs(EnglishTranslator::make(), $store, $this->createMock(Steps::class), fn () => time(), $this->dir.'/locks'), $store];
    }

    private function loaded(): ReflectionProperty
    {
        return new ReflectionProperty(MillwrightServiceProvider::class, 'loadedAs');
    }
}

/** The installed Millwright, as the test sets it: the plan moves it to 1.1.0. */
class InstalledAs extends StepRunner
{
    public ?string $installed = '1.1.0';

    protected function installedVersion(): ?string
    {
        return $this->installed;
    }
}
