<?php

namespace ErnestDefoe\Millwright\Console;

use ErnestDefoe\Millwright\Run\Status;
use Flarum\Console\AbstractCommand;
use Flarum\Foundation\Paths;

/**
 * `php flarum millwright:status`: whether an update is running, before anybody
 * touches vendor/. Exit status 0 idle, 1 running, 2 stopped while swapping files.
 *
 * Booting Flarum is exactly what a half-swapped forum cannot do, so the same
 * answer is also `vendor/bin/millwright-status`, which needs only Composer's
 * autoloader. See Run\Status.
 */
class StatusCommand extends AbstractCommand
{
    public function __construct(protected Paths $paths)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('millwright:status')
            ->setDescription('Say whether a Millwright update is running (exit 0 idle, 1 running, 2 stopped while swapping files)');
    }

    protected function fire(): int
    {
        $status = Status::of($this->paths->storage);

        foreach ($status['lines'] as $line) {
            $this->info($line);
        }

        return $status['code'];
    }
}
