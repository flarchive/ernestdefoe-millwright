<?php

namespace ErnestDefoe\Millwright\Console;

use ErnestDefoe\Millwright\Run\Status;
use Flarum\Console\AbstractCommand;
use Flarum\Foundation\Paths;

/**
 * Needs a forum that boots; bin/millwright-status gives the same answer when it cannot.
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
            ->setDescription('Say whether a Millwright update is running (exit 0 idle, 1 running, 2 stopped while swapping files, 3 stuck)');
    }

    protected function fire(): int
    {
        $status = Status::of($this->paths->storage, $this->paths->vendor);

        foreach ($status['lines'] as $line) {
            $this->info($line);
        }

        return $status['code'];
    }
}
