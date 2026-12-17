<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Plan\LockDiff;
use ErnestDefoe\Millwright\Plan\Lockstep;
use ErnestDefoe\Millwright\Run\StoppedBeforeChange;

/**
 * The plan never leaves illuminate/* on two versions (see Plan\Lockstep).
 *
 * When the resolve moved part of the family, every installed member is
 * updated on top of that result with `--with-dependencies`: the same as
 * `composer update 'illuminate/*' -w`, the by-hand fix for edonline's run
 * r20261217-182621-9a84b6. Only when the first resolve left the family
 * split, so the usual update (illuminate untouched, or all of it moved)
 * costs no second resolve.
 *
 * If even that cannot agree (a pin, a conflict), the run stops here with
 * composer.json and the lock put back: nothing has moved yet. A removal only
 * takes packages away, so it never splits the family.
 */
class KeepInStep
{
    /**
     * @param \Closure(list<string>):array{code:int, output:string} $composer runs Composer as the planner does
     * @param \Closure():void $putBack composer.json and the lock back from the run's copies
     */
    public function __construct(
        protected RunContext $run,
        protected \Closure $composer,
        protected \Closure $putBack,
    ) {
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return array{lock:array<string,mixed>, notes:list<string>}
     */
    public function keep(array $before, array $after): array
    {
        $run = $this->run;

        if ($run->mode === 'remove' || Lockstep::mixed($after) === [] || ! Lockstep::moved((new LockDiff())->between($before, $after))) {
            return ['lock' => $after, 'notes' => []];
        }

        $family = Lockstep::installed($after);
        $result = ($this->composer)(array_merge(['update'], $family, ['--with-dependencies', '--no-install']));
        $widened = RunContext::readJson($run->installPath.'/composer.lock');
        $mixed = Lockstep::mixed($widened);

        if ($result['code'] === 0 && $mixed === []) {
            return ['lock' => $widened, 'notes' => [
                $run->translator->trans('ernestdefoe-millwright.api.composer.lockstep_widened', ['count' => count($family), 'family' => 'illuminate/*']),
            ]];
        }

        // A failed resolve writes no lock, so what it read is still the first result's split.
        $mixed = $mixed === [] ? Lockstep::mixed($after) : $mixed;
        ($this->putBack)();

        throw new StoppedBeforeChange(
            $run->translator->trans('ernestdefoe-millwright.api.composer.lockstep_refused', ['family' => 'illuminate/*', 'versions' => Lockstep::describe($mixed)])
            .($result['code'] !== 0 ? "\n".$result['output'] : '')
        );
    }
}
