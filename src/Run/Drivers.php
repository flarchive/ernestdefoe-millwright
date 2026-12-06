<?php

namespace ErnestDefoe\Millwright\Run;

use Flarum\Locale\TranslatorInterface;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SyncQueue;
use Psr\Log\LoggerInterface;

/**
 * Decides what, if anything, should be turning the handle in the background.
 *
 * The queue is used when there is one and ignored when there is not, and
 * neither case is special. Flarum ships with the sync queue, which runs a
 * "queued" job inline in the request that dispatched it — so dispatching there
 * would produce exactly the long request this design exists to avoid, on the
 * hosts least able to survive one. So it is detected and skipped.
 *
 * Whatever is decided here, the admin page keeps polling. The queue makes an
 * update continue after the tab is closed; it is never what makes it work.
 */
class Drivers
{
    /** The table Flarum core's database queue driver stores jobs in. */
    public const FLARUM_QUEUE_TABLE = 'queue_jobs';

    public function __construct(
        protected TranslatorInterface $translator,
        protected QueueFactory $queue,
        protected LoggerInterface $log,
    ) {
    }

    /**
     * True when a real worker exists to carry a run on in the background.
     */
    public function hasWorker(): bool
    {
        try {
            return ! ($this->unwrap($this->queue->connection()) instanceof SyncQueue);
        } catch (\Throwable $e) {
            // A misconfigured queue is not a reason to refuse to update. Fall
            // back to the driver that always works, and say why in the log.
            $this->log->warning('[millwright] the queue could not be asked whether a worker is running, so updates are driven by the admin page: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Flarum wraps the real queue in RoutingQueue, so an `instanceof
     * SyncQueue` check on what the container hands back is ALWAYS false — even
     * on a stock install where the thing inside is the sync queue.
     *
     * Caught by running this against a real forum rather than by reading the
     * code: the check reported "a worker is available" on an install that had
     * none, which would have dispatched a job that ran inline in the request —
     * precisely the long request this design exists to avoid, on precisely the
     * hosts least able to survive one.
     */
    protected function unwrap(mixed $queue): mixed
    {
        // getDriver() is public on RoutingQueue; anything else is already the
        // driver, and anything unfamiliar is left exactly as it came.
        if (is_object($queue) && method_exists($queue, 'getDriver')) {
            $inner = $queue->getDriver();

            return is_object($inner) ? $inner : $queue;
        }

        return $queue;
    }

    /**
     * Ask a worker to help, if one exists. Safe to call when none does.
     */
    public function nudge(string $runId): bool
    {
        if (! $this->hasWorker()) {
            return false;
        }

        try {
            $this->queue->connection()->push(new StepJob($runId));

            return true;
        } catch (\Throwable $e) {
            $this->log->warning("[millwright] could not hand run $runId to the queue, so the admin page drives it: ".$e->getMessage());

            /*
             * Not fatal on purpose, and this is the one place that is right.
             * A queue that cannot be dispatched to is a reason to fall back to
             * polling, not a reason to fail the update — and the update is
             * already running, so the user is not left wondering. The alternative
             * is refusing the work entirely because a background system nobody
             * asked about is unhappy.
             */
            return false;
        }
    }

    /**
     * Take this run's waiting StepJobs off the queue, before a swap that removes
     * Millwright (the hand-over to Flarum's Extension Manager). A job left
     * there fails as an "incomplete class" in any worker that starts after the
     * swap: the run is started with one queued, and on a forum whose worker is
     * not running it simply waits (rehearse21, 2026-12-06). The page drives the
     * run either way. Redis and database queues; others are left as they are.
     *
     * @return int how many were taken off
     */
    public function forgetQueued(string $runId): int
    {
        try {
            $queue = $this->unwrap($this->queue->connection());

            if ($queue instanceof RedisQueue) {
                $redis = $queue->getConnection();
                $key = $queue->getQueue(null);
                $removed = 0;

                // Called by name: illuminate/redis is the forum's, and its connection class varies by client.
                foreach ((array) call_user_func([$redis, 'lrange'], $key, 0, -1) as $payload) {
                    $removed += self::isFor((string) $payload, $runId) ? (int) call_user_func([$redis, 'lrem'], $key, 1, $payload) : 0;
                }

                return $removed;
            }

            if ($queue instanceof DatabaseQueue) {
                // The table Flarum's own database queue is built with (Queue\QueueServiceProvider).
                $table = self::FLARUM_QUEUE_TABLE;
                $rows = $queue->getDatabase()->table($table)->where('queue', $queue->getQueue(null))->get(['id', 'payload']);
                $ids = $rows->filter(fn ($row) => self::isFor((string) $row->payload, $runId))->pluck('id')->all();

                return $ids === [] ? 0 : $queue->getDatabase()->table($table)->whereIn('id', $ids)->delete();
            }
        } catch (\Throwable $e) {
            $this->log->warning("[millwright] could not take run $runId's jobs off the queue before the hand-over: ".$e->getMessage());
        }

        return 0;
    }

    /** A queued payload that is a StepJob for this run. */
    public static function isFor(string $payload, string $runId): bool
    {
        $data = json_decode($payload, true);

        return is_array($data) && ($data['data']['commandName'] ?? null) === StepJob::class
            && str_contains((string) ($data['data']['command'] ?? ''), '"'.$runId.'"');
    }

    /**
     * What to tell the admin about how this will proceed.
     */
    public function describe(): string
    {
        return $this->hasWorker()
            ? $this->translator->trans('ernestdefoe-millwright.api.run.worker_available')
            : $this->translator->trans('ernestdefoe-millwright.api.run.no_worker');
    }
}
