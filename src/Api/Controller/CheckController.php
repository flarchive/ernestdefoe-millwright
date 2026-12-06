<?php

namespace ErnestDefoe\Millwright\Api\Controller;

use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Host\Web;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Check now, rather than waiting for tonight's scheduled run.
 *
 * Cheap enough to be a button: one HTTP call per Flarum extension, no
 * Composer, no resolve. On this forum that is about ten calls, not the 130 it
 * would be without the filter in UpdateCheck::interesting().
 */
class CheckController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected Web $web,
        protected UpdateCheck $check,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        // The same check as the console command, protected repositories
        // included: see UpdateCheck::refreshSite().
        $result = $this->check->refreshSite($this->translator, $this->paths->base, $this->web, 20.0);

        if ($result === null) {
            throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.check.no_lock'), 'missing_lock_file', 500);
        }

        return new JsonResponse([
            'updates' => [
                'available' => $result['updates'],
                'checkedAt' => $result['checkedAt'],
                'stale' => false,
                'uncheckable' => $result['uncheckable'],
                'tracking' => $result['tracking'],
            ],
        ]);
    }
}
