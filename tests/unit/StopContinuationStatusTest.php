<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Swapping;
use ErnestDefoe\Millwright\Run\Continuation;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\Status;
use ErnestDefoe\Millwright\Run\StepRunner;
use ErnestDefoe\Millwright\Run\Steps;
use ErnestDefoe\Millwright\Run\Stopping;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Tests\unit\Unreached;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Stop while a step holds the lock, Continuation's choice of runs, and what
 * the status command reports for a swap that is running, stuck or finished.
 */
class StopContinuationStatusTest extends TestCase
{
    private string $storage;

    private string $base;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir().'/mw-follow-'.bin2hex(random_bytes(4));
        $this->base = $this->storage.'/site';
        mkdir($this->runs(), 0775, true);
        mkdir($this->storage.'/millwright/locks', 0775, true);
        mkdir($this->base.'/vendor', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwx '.escapeshellarg($this->storage).'; rm -rf '.escapeshellarg($this->storage));
    }

    /** The page drives steps back to back: a Stop that finds the lock held is honoured by the next step. */
    public function test_a_stop_left_for_the_next_step_stops_the_run_and_puts_the_manifests_back(): void
    {
        [$runner, $steps] = $this->runner(['plan' => ['resolve'], 'fetch' => ['a', 'b'], 'apply' => ['swap']]);
        $runner->begin('r1');
        $runner->step('r1');
        $runner->step('r1');
        $this->manifests('r1');
        chmod($this->base.'/composer.lock', 0640);

        Stopping::request($this->runs(), 'r1', 'Admin', $this->base);
        $run = $runner->step('r1');

        $this->assertSame(0640, fileperms($this->base.'/composer.lock') & 0777, 'the put-back lost the file mode');
        $this->assertSame([], glob($this->base.'/composer.lock.millwright-*') ?: [], 'a temporary file was left behind');

        $this->assertSame(Run::FAILED, $run->state);
        $this->assertSame('Stopped by Admin', $run->error);
        $this->assertNotNull($run->errorStep);
        $this->assertSame('{"before":true}', file_get_contents($this->base.'/composer.lock'), 'the rewritten lock stayed');
        $this->assertNotContains('apply:swap', $steps->done);
        $this->assertFileDoesNotExist($this->runs().'/r1/'.Stopping::FILE);
    }

    public function test_a_stop_that_arrives_once_files_are_moving_is_dropped(): void
    {
        [$runner, $steps] = $this->runner(['plan' => [], 'fetch' => [], 'apply' => ['swap', 'more']]);
        $runner->begin('r1');
        do {
            $run = $runner->step('r1');
        } while ($run->phase !== 'apply' || $run->items === []);
        $runner->step('r1');
        @mkdir($this->runs().'/r1');

        Stopping::request($this->runs(), 'r1', 'Admin', $this->base);
        $run = $runner->step('r1');

        // Carried on, not stopped: with nothing to finalise it now ends in the same call (StepRunner::leavePhase).
        $this->assertContains($run->state, [Run::RUNNING, Run::DONE]);
        $this->assertNull($run->error);
        $this->assertContains('apply:more', $steps->done);
    }

    public function test_continuation_leaves_a_command_line_run_alone(): void
    {
        $this->live('r1', Run::RUNNING);
        $this->assertSame('r1', Continuation::due($this->runs(), time() + 600));

        touch($this->runs().'/r1/'.Continuation::CLI_DRIVEN);
        $this->assertNull(Continuation::due($this->runs(), time() + 600));
    }

    public function test_continuation_leaves_a_lock_it_cannot_take_alone(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write anything');
        }

        $this->live('r1', Run::RUNNING);
        touch($lock = $this->storage.'/millwright/locks/r1.lock');
        chmod($lock, 0444);

        $this->assertNull(Continuation::due($this->runs(), time() + 600));
    }

    public function test_a_finished_run_clears_only_its_own_pointer(): void
    {
        $this->live('r1', Run::DONE);
        $this->assertNull(Continuation::due($this->runs(), time() + 600));
        $this->assertFileDoesNotExist($this->runs().'/live');
    }

    /** After Millwright replaced itself, Finishing up goes to a fresh process. */
    public function test_continuation_stops_before_finishing_up_after_a_self_update(): void
    {
        [$runner, $steps] = $this->runner(['plan' => [], 'fetch' => [], 'apply' => ['swap'], 'finalise' => ['register', 'caches']]);
        $runner->begin('r1');
        @mkdir($this->runs().'/r1');
        file_put_contents($this->runs().'/r1/plan.json', json_encode(['changes' => [['op' => 'replace', 'package' => 'ernestdefoe/millwright', 'from' => '1', 'to' => '2']]]));

        (new Continuation($runner, new NullLogger()))->drive('r1', time() + 20, $this->runs());

        $this->assertContains('apply:swap', $steps->done);
        $this->assertNotContains('finalise:register', $steps->done);
    }

    public function test_status_gives_the_recovery_procedure_when_settling_failed(): void
    {
        (new RunStore(EnglishTranslator::make(), $this->runs()))->save(Run::start('r1', time()));
        Swapping::begin(EnglishTranslator::make(), $this->base.'/vendor', $this->storage, 'r1');
        Swapping::failed($this->base.'/vendor', $this->storage);

        $status = Status::of($this->storage, $this->base.'/vendor');

        $this->assertSame(Status::STUCK, $status['code']);
        $this->assertStringContainsString('composer install', implode(' ', $status['lines']));
        $this->assertStringContainsString(Swapping::FILE, implode(' ', $status['lines']));
    }

    public function test_status_is_not_idle_while_a_lock_is_held(): void
    {
        $lock = $this->storage.'/millwright/locks/undo.lock';
        exec('php -r '.escapeshellarg('$h = fopen("'.$lock.'", "c"); flock($h, LOCK_EX); sleep(3);').' > /dev/null 2>&1 &');
        usleep(500_000);

        $this->assertSame(Status::RUNNING, Status::of($this->storage, $this->base.'/vendor')['code']);
    }

    /** A Stop accepted while the last download runs is honoured before the swap can begin. */
    public function test_a_stop_accepted_during_the_last_download_stops_before_the_swap(): void
    {
        [$runner, $steps] = $this->runner(['plan' => ['resolve'], 'fetch' => ['a', 'b'], 'apply' => ['swap']]);
        $runner->begin('r1');
        $this->manifests('r1');

        do {
            $run = $runner->step('r1');
        } while (! ($run->phase === 'fetch' && $run->current() === 'b'));
        $this->assertTrue(Stopping::allowed($run), 'the stop endpoint accepts a stop now (202 "stopping")');

        // Stop pressed while the step downloading 'b' holds the lock.
        $prop = new \ReflectionProperty(StepRunner::class, 'steps');
        $inner = $prop->getValue($runner);
        $prop->setValue($runner, new class($inner, $this->runs(), $this->base) implements Steps {
            public function __construct(private Steps $inner, private string $runs, private string $base)
            {
            }

            public function itemsFor(string $phase, Run $run): array
            {
                return $this->inner->itemsFor($phase, $run);
            }

            public function doItem(string $phase, string $item, Run $run): ?string
            {
                Stopping::request($this->runs, $run->id, 'Admin', $this->base);

                return $this->inner->doItem($phase, $item, $run);
            }
        });
        $run = $runner->step('r1');
        $prop->setValue($runner, $inner);

        for ($i = 0; $i < 4 && $run->state === Run::RUNNING && ! in_array('apply:swap', $steps->done, true); $i++) {
            $run = $runner->step('r1');
        }

        $this->assertNotContains('apply:swap', $steps->done, 'the stop the API accepted was dropped and the files were swapped');
        $this->assertSame(Run::FAILED, $run->state);
    }

    /** Answered "stopping" after the step leaving the downloads had checked for one: still honoured before the swap. */
    public function test_a_stop_accepted_as_the_downloads_end_is_honoured_before_the_swap(): void
    {
        [$runner, $steps] = $this->runner(['plan' => ['resolve'], 'fetch' => ['a'], 'apply' => ['swap']]);
        $runner->begin('r1');
        $this->manifests('r1');

        do {
            $run = $runner->step('r1');
        } while ($run->phase !== 'apply');

        // The lock is still held by that step; StopController leaves the request (202).
        Stopping::request($this->runs(), 'r1', 'Admin', $this->base);

        for ($i = 0; $i < 4 && $run->state === Run::RUNNING; $i++) {
            $run = $runner->step('r1');
        }

        $this->assertNotContains('apply:swap', $steps->done, 'the stop the API accepted was dropped and the files were swapped');
        $this->assertSame('Stopped by Admin', $run->error);
        $this->assertSame('{"before":true}', file_get_contents($this->base.'/composer.lock'));
    }

    /** Once the swap's step has begun, a Stop is refused (409), never answered "stopping" and then dropped. */
    public function test_a_stop_after_the_swap_began_is_refused(): void
    {
        [$runner] = $this->runner(['plan' => [], 'fetch' => [], 'apply' => ['swap']]);
        $runner->begin('r1');
        @mkdir($this->runs().'/r1');

        do {
            $run = $runner->step('r1');
        } while ($run->phase !== 'apply' || $run->items === []);

        $this->assertFalse(Stopping::request($this->runs(), 'r1', 'Admin', $this->base));
        $this->assertFileDoesNotExist($this->runs().'/r1/'.Stopping::FILE);
    }

    /** A Stop that cannot be written is not "too late": it says which file it could not write. */
    public function test_a_stop_that_cannot_be_written_says_so_rather_than_too_late(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }

        [$runner] = $this->runner(['plan' => ['resolve'], 'fetch' => ['a'], 'apply' => ['swap']]);
        $runner->begin('r1');
        @mkdir($this->runs().'/r1');
        chmod($this->runs().'/r1', 0555);

        try {
            Stopping::request($this->runs(), 'r1', 'Admin', $this->base);

            throw new Unreached('a Stop that could not be written was answered as too late, or as accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame($this->runs().'/r1/'.Stopping::FILE, $e->getMessage());
        } finally {
            chmod($this->runs().'/r1', 0775);
        }
    }

    /** A Stop that could not put the manifests back says so, with where the saved copies are. */
    public function test_a_stop_that_cannot_put_the_manifests_back_says_so(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }

        [$runner] = $this->runner(['plan' => ['resolve'], 'fetch' => ['a', 'b'], 'apply' => ['swap']]);
        $runner->begin('r1');
        $runner->step('r1');
        $this->manifests('r1');
        chmod($this->base, 0555);

        try {
            Stopping::request($this->runs(), 'r1', 'Admin', $this->base);
            $run = $runner->step('r1');
        } finally {
            chmod($this->base, 0775);
        }

        $this->assertSame(Run::FAILED, $run->state);
        $this->assertStringContainsString('composer.lock could not be put back', (string) $run->log[array_key_last($run->log)]);
    }

    private function runs(): string
    {
        return $this->storage.'/millwright/runs';
    }

    private function live(string $id, string $state): void
    {
        @mkdir($this->runs().'/'.$id, 0775, true);
        file_put_contents($this->runs().'/'.$id.'.json', json_encode(['id' => $id, 'state' => $state]));
        file_put_contents($this->runs().'/live', json_encode(['id' => $id, 'movedAt' => time()]));
    }

    private function manifests(string $id): void
    {
        @mkdir($this->runs().'/'.$id, 0775, true);
        file_put_contents($this->runs()."/$id/composer.lock.before", '{"before":true}');
        file_put_contents($this->base.'/composer.lock', '{"rewritten":true}');
    }

    /** @return array{StepRunner, object} */
    private function runner(array $plan): array
    {
        $steps = new class($plan) implements Steps {
            public array $done = [];

            public function __construct(private array $plan)
            {
            }

            public function itemsFor(string $phase, Run $run): array
            {
                return $this->plan[$phase] ?? [];
            }

            public function doItem(string $phase, string $item, Run $run): ?string
            {
                $this->done[] = "$phase:$item";

                return "$phase $item";
            }
        };

        return [new StepRunner(EnglishTranslator::make(), new RunStore(EnglishTranslator::make(), $this->runs()), $steps, fn () => time(), $this->storage.'/millwright/locks'), $steps];
    }
}
