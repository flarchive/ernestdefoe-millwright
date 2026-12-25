<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Swapping;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\Status;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use PHPUnit\Framework\TestCase;

/**
 * What a person or script checks before touching vendor/: a `composer install`
 * run by hand mid-update overwrote the autoloader under it (edonline, 2026-12-02).
 */
class StatusTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir().'/mw-status-'.bin2hex(random_bytes(4));
        mkdir($this->storage.'/millwright/locks', 0775, true);
        mkdir($this->storage.'/vendor', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->storage));
    }

    public function test_idle_when_no_update_is_running(): void
    {
        $this->assertSame(Status::IDLE, Status::of($this->storage, $this->storage.'/vendor')['code']);
    }

    public function test_a_running_update_is_running_until_it_finishes(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->storage.'/millwright/runs');
        $run = Run::start('r1', time());
        $store->save($run);

        $status = Status::of($this->storage, $this->storage.'/vendor');
        $this->assertSame(Status::RUNNING, $status['code']);
        $this->assertStringContainsString('Update r1 is running', $status['lines'][0]);

        $store->save($run->finished(time(), 'Finished'));
        $this->assertSame(Status::IDLE, Status::of($this->storage, $this->storage.'/vendor')['code']);
    }

    /** A run saved by an older version has no runs/live: the record itself still counts. */
    public function test_a_running_record_without_the_live_pointer_is_still_running(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->storage.'/millwright/runs');
        $store->save(Run::start('r1', time()));
        unlink($this->storage.'/millwright/runs/live');

        $this->assertSame(Status::RUNNING, Status::of($this->storage, $this->storage.'/vendor')['code']);
    }

    public function test_it_says_when_a_step_holds_the_lock(): void
    {
        (new RunStore(EnglishTranslator::make(), $this->storage.'/millwright/runs'))->save(Run::start('r1', time()));
        $lock = fopen($this->storage.'/millwright/locks/r1.lock', 'c');
        flock($lock, LOCK_EX);

        // Another process asks: flock locks are per open file description.
        exec('php -r '.escapeshellarg('require "'.dirname(__DIR__, 2).'/vendor/autoload.php"; echo implode("\n", ErnestDefoe\Millwright\Run\Status::of("'.$this->storage.'", "'.$this->storage.'/vendor")["lines"]);'), $out);

        $this->assertStringContainsString('a step is working on it right now', implode("\n", $out));
        fclose($lock);
    }

    public function test_a_swap_nothing_is_working_on_says_to_load_a_page_not_to_run_composer(): void
    {
        (new RunStore(EnglishTranslator::make(), $this->storage.'/millwright/runs'))->save(Run::start('r1', time()));
        Swapping::begin(EnglishTranslator::make(), $this->storage.'/vendor', $this->storage, 'r1');

        $status = Status::of($this->storage, $this->storage.'/vendor');
        $this->assertSame(Status::STOPPED_MID_SWAP, $status['code']);
        $this->assertStringContainsString('Do not run composer', implode(' ', $status['lines']));
    }
}
