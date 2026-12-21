<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\StepJob;
use ErnestDefoe\Millwright\Run\StepRunner;
use Illuminate\Contracts\Queue\Queue;
use PHPUnit\Framework\TestCase;

/**
 * Dev, 2026-12-06: after the hand-over swap removed Millwright, two Millwright
 * StepJobs failed in Horizon as an "incomplete class".
 */
class HandOverQueueTest extends TestCase
{
    /** After the swap it runs no more old code and queues nothing: finalise is the Extension Manager's, driven by the page. */
    public function test_after_the_hand_over_it_stops_and_queues_nothing(): void
    {
        $runner = $this->createMock(StepRunner::class);
        $runner->expects($this->never())->method('step');
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->never())->method('push');
        $queue->expects($this->never())->method('pushRaw');

        (new HandedOverStepJob('r1'))->handle($runner, $this->createMock(RunStore::class), $queue);
    }

    /**
     * The run starts with a StepJob queued. On a forum whose worker is not running it just waits, and once
     * the hand-over has removed Millwright any worker that takes it fails (rehearse21, 2026-12-06: one was left).
     * So before the swap this run's jobs come off the queue, and nothing else does.
     */
    public function test_before_a_hand_over_swap_this_runs_queued_jobs_are_taken_off_the_queue(): void
    {
        $ours = json_encode(['data' => ['commandName' => StepJob::class, 'command' => serialize(new StepJob('r1'))]]);
        $other = json_encode(['data' => ['commandName' => StepJob::class, 'command' => serialize(new StepJob('r2'))]]);
        $mail = json_encode(['data' => ['commandName' => 'Flarum\\Mail\\Job', 'command' => 'r1']]);
        $list = new MemoryList([$ours, $mail, $ours, $other]);
        $factory = $this->createMock(\Illuminate\Contracts\Queue\Factory::class);
        $factory->method('connection')->willReturn(new MemoryRedisQueue($list));

        $removed = (new \ErnestDefoe\Millwright\Run\Drivers(\ErnestDefoe\Millwright\Tests\unit\EnglishTranslator::make(), $factory, new \Psr\Log\NullLogger()))->forgetQueued('r1');

        $this->assertSame(2, $removed);
        $this->assertSame([$mail, $other], $list->items);
    }

    /** The same on Flarum's database queue (shared hosts that run a worker from cron). */
    public function test_the_database_queue_is_cleared_the_same_way(): void
    {
        $db = new \Illuminate\Database\SQLiteConnection(new \PDO('sqlite::memory:'));
        $db->getSchemaBuilder()->create(\ErnestDefoe\Millwright\Run\Drivers::FLARUM_QUEUE_TABLE, function ($t) {
            $t->increments('id');
            $t->string('queue');
            $t->text('payload');
        });
        $table = $db->table(\ErnestDefoe\Millwright\Run\Drivers::FLARUM_QUEUE_TABLE);
        foreach (['r1', 'r2', 'r1'] as $id) {
            $table->insert(['queue' => 'default', 'payload' => json_encode(['data' => ['commandName' => StepJob::class, 'command' => serialize(new StepJob($id))]])]);
        }
        $factory = $this->createMock(\Illuminate\Contracts\Queue\Factory::class);
        $factory->method('connection')->willReturn(new \Illuminate\Queue\DatabaseQueue($db, \ErnestDefoe\Millwright\Run\Drivers::FLARUM_QUEUE_TABLE));

        $removed = (new \ErnestDefoe\Millwright\Run\Drivers(\ErnestDefoe\Millwright\Tests\unit\EnglishTranslator::make(), $factory, new \Psr\Log\NullLogger()))->forgetQueued('r1');

        $this->assertSame(2, $removed);
        $this->assertSame(1, $db->table(\ErnestDefoe\Millwright\Run\Drivers::FLARUM_QUEUE_TABLE)->count());
    }

    /** Wired: the swap of a hand-over plan clears them before any file moves, with the Drivers the container builds. */
    public function test_the_hand_over_swap_clears_the_queue_before_the_files_move(): void
    {
        $steps = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerSteps.php');
        $factory = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerStepsFactory.php');
        $provider = (string) file_get_contents(dirname(__DIR__, 2).'/src/MillwrightServiceProvider.php');

        $this->assertMatchesRegularExpression('/if \(HandOver::applies\(\$plan\)\) \{\s*\$this->drivers->forgetQueued\(\$run->runId\(\)\);\s*\}[\s\S]*SwapFinisher::preload\(\);[\s\S]*finishOrPutBack/', $steps);
        $this->assertStringContainsString('$this->drivers', $factory);
        $this->assertStringContainsString('$container->make(Drivers::class)', $provider);
    }

    public function test_before_the_hand_over_it_carries_on_as_before(): void
    {
        $this->assertFalse((fn () => $this->handedOver())->call(new StepJob('r1')), 'Millwright\'s own files are on disk.');
    }
}

class HandedOverStepJob extends StepJob
{
    protected function handedOver(): bool
    {
        return true;
    }
}

/** A Redis list in memory, with the two commands forgetQueued uses. */
class MemoryList
{
    /** @param list<string> $items */
    public function __construct(public array $items)
    {
    }

    public function lrange(string $key, int $from, int $to): array
    {
        return $this->items;
    }

    public function lrem(string $key, int $count, string $value): int
    {
        $at = array_search($value, $this->items, true);
        if ($at === false) {
            return 0;
        }
        array_splice($this->items, (int) $at, 1);

        return 1;
    }
}

class MemoryRedisQueue extends \Illuminate\Queue\RedisQueue
{
    public function __construct(public MemoryList $list)
    {
    }

    public function getConnection()
    {
        return $this->list;
    }

    public function getQueue($queue)
    {
        return 'queues:default';
    }
}
