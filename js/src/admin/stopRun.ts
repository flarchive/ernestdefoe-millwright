import app from 'flarum/admin/app';
import apiUrl from './apiUrl';
import { confirmAction } from './components/ConfirmModal';
import { alertError } from './errors';
import type { StepPayload } from './types';

/** Stop is asked for: what the update already changed stays until Undo. */
export function confirmStop(stop: () => void) {
  confirmAction({
    title: app.translator.trans('ernestdefoe-millwright.admin.run.stop'),
    message: app.translator.trans('ernestdefoe-millwright.admin.run.stop_confirm'),
    confirmText: app.translator.trans('ernestdefoe-millwright.admin.run.stop'),
    danger: true,
    onconfirm: stop,
  });
}

/**
 * Ends the run between two steps (Api\Controller\StopController). Refused, with
 * the reason shown, while the new files are going in: that takes seconds.
 */
export function stopRun(): Promise<StepPayload> {
  return app.request<StepPayload>({
    method: 'POST',
    url: apiUrl() + '/millwright/stop',
    errorHandler: alertError('ernestdefoe-millwright.admin.run.stop_failed'),
  });
}
