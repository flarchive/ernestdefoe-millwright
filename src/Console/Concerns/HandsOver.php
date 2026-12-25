<?php

namespace ErnestDefoe\Millwright\Console\Concerns;

use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Plan\HandOver;

/**
 * `millwright:update --hand-over`: the hand-over to Flarum's Extension Manager
 * by itself, for a forum already on Flarum 2.1 or newer (Flarum updated by
 * hand, or Flarum 2.0's own Extension Manager beside Millwright). Before this,
 * those forums only read that everything was up to date.
 */
trait HandsOver
{
    /** The hand-over by itself, on a forum already on Flarum 2.1: the admin page's "Hand over" button. */
    protected function handOverAlone(): int
    {
        if ($this->input->getArgument('packages') !== [] || $this->input->getOption('all')) {
            $this->error('--hand-over names its own packages: pass it alone. Nothing was started.');

            return 1;
        }

        $due = $this->handOverDue();

        if ($due === null) {
            $this->error($this->translator->trans('ernestdefoe-millwright.api.start.no_hand_over'));

            return 1;
        }

        // Millwright only: the Extension Manager need not be installed yet.
        if (($code = $this->refuseToStart([HandOver::MILLWRIGHT])) !== null) {
            return $code;
        }

        $this->info("Handing over to Flarum's Extension Manager on Flarum $due");

        return $this->begin([HandOver::EXTENSION_MANAGER, HandOver::MILLWRIGHT], fn () => [], $due);
    }

    /** After "up to date": what such a forum still has to do. */
    protected function suggestHandOver(): void
    {
        if (($due = $this->handOverDue()) !== null) {
            $this->info("This forum runs Flarum $due, which comes with its own Extension Manager to take over from Millwright. "
                .'Run `php flarum millwright:update --hand-over` to hand over.');
        }
    }

    protected function handOverDue(): ?string
    {
        return HandOver::dueNow(array_values((array) (StateFile::read($this->paths->base.'/composer.lock')['packages'] ?? [])));
    }
}
