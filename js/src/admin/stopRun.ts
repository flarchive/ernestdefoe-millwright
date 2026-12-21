import app from 'flarum/admin/app';
import apiUrl from './apiUrl';
import { confirmAction } from './components/ConfirmModal';
import { alertError } from './errors';
import type { StepPayload } from './types';

export function confirmStop(stop: () => void) {
  confirmAction({
    title: app.translator.trans('ernestdefoe-millwright.admin.run.stop'),
    message: app.translator.trans('ernestdefoe-millwright.admin.run.stop_confirm'),
    confirmText: app.translator.trans('ernestdefoe-millwright.admin.run.stop'),
    danger: true,
    onconfirm: stop,
  });
}

/** Names the run the admin confirmed, so a newer run is never stopped by mistake. */
export function stopRun(runId: string): Promise<StepPayload> {
  return app.request<StepPayload>({
    method: 'POST',
    url: apiUrl() + '/millwright/stop',
    body: { run: runId },
    errorHandler: alertError('ernestdefoe-millwright.admin.run.stop_failed'),
  });
}
