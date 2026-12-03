<?php

namespace ErnestDefoe\Millwright\Api\Controller;

use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\StepRunner;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Stop the update the admin confirmed, between two steps.
 *
 * Only before any file has moved (working out what changes, downloading). Once
 * the new files are in, stopping would leave enabled extensions' code ahead of
 * their database changes; such a run is finished and then undone instead.
 */
class StopController implements RequestHandlerInterface
{
    /** The phases in which nothing in vendor/ or the database has changed yet. */
    public const STOPPABLE = ['plan', 'fetch'];

    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $runs,
        protected StepRunner $runner,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $confirmed = (string) (((array) $request->getParsedBody())['run'] ?? '');
        $run = $this->runs->latest();

        if ($run === null || $run->id !== $confirmed || $run->isFinished()) {
            throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.run.stop_gone'), 'run_gone', 409);
        }

        $run = $this->runner->whileHolding($run->id, $this->translator->trans('ernestdefoe-millwright.api.rollback.busy'), function () use ($run, $actor): Run {
            $current = $this->runs->load($run->id) ?? $run;

            if ($current->isFinished()) {
                return $current;
            }

            if (! self::stoppable($current)) {
                throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.run.stop_too_late'), 'stop_too_late', 409);
            }

            $where = $current->phase.($current->current() !== null ? ' → '.$current->current() : '');
            $stopped = $this->translator->trans('ernestdefoe-millwright.api.run.stopped_by', ['name' => $actor->display_name]);
            $current = $current->failed($stopped, $where, time(), $this->runner->failedNote($where, $stopped));
            $this->runs->save($current);

            return $current;
        });

        return new JsonResponse(['run' => $this->runs->present($run)]);
    }

    public static function stoppable(Run $run): bool
    {
        return in_array($run->phase, self::STOPPABLE, true);
    }
}
