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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Stop, Continuation and Status, after Ian's review of flarum/framework#5659.
 */
class ReviewFollowUpTest extends TestCase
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

        Stopping::request($this->runs(), 'r1', 'Admin', $this->base);
        $run = $runner->step('r1');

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
