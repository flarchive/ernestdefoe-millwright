import app from 'flarum/admin/app';
import apiUrl from '../apiUrl';
import { alertError, errorPayload } from '../errors';
import { canStop, handOverDone, handOverSwapGap, isSwappingAnswer, millwrightGone, pollOutcome, runIsOver, shouldPoll, stillStopping } from '../runState';
import { confirmStop, stopRun } from '../stopRun';
import type { RollbackPayload, Run, StatePayload, StepPayload } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
import { confirmAction } from './ConfirmModal';

const PHASES = ['plan', 'fetch', 'apply', 'finalise'];

/** The runner's own step names ("register", "code cache"), which have a label for people. */
const STEPS = [
  'check_the_site',
  'work_out_what_changes',
  'check_file_permissions',
  'put_the_new_files_in_place',
  'register',
  'migrations',
  'assets',
  'caches',
  'code_cache',
  'check_the_site_again',
  'tidy_the_trash',
];

/** A step's name for people. A package name is shown as it is. */
function stepLabel(item: string): string {
  const step = String(item).replace(/ /g, '_');

  return STEPS.includes(step) ? app.translator.trans('ernestdefoe-millwright.admin.run.steps.' + step, {}, true) : item;
}

/** "finalise → register" from the runner, as "Finishing up → Updating Composer's records". */
function whereLabel(where: string | null): string {
  if (!where) return '';
  const [raw, item] = String(where).split(' → ');
  const phase = raw.replace(/ \(planning\)$/, '');
  const named = PHASES.includes(phase) ? app.translator.trans('ernestdefoe-millwright.admin.run.phases.' + phase, {}, true) : phase;

  return item ? named + ' → ' + stepLabel(item) : named;
}

export interface RunPanelAttrs extends ComponentAttrs {
  run: Run | null;
  driver: string | null;
  busy: boolean;
  stale: boolean;
  rollbackNote: string | null;
  onprogress: (data: StepPayload) => void;
  ondone: (run: Run | null) => void;
  onrollback: (data: RollbackPayload) => void;
  /** The hand-over to Flarum's Extension Manager is done: the page shows nothing else and asks nothing more of Millwright. */
  onhandedover?: () => void;
  ondismiss: () => void;
}

/**
 * What is happening, while it happens.
 *
 * This panel is the product. An update that works but shows a spinner is the
 * thing being replaced — the complaint that started all of this was not "it
 * failed", it was "the status has been showing running for a while and I don't
 * know what is going on". So every piece of state the server knows is on screen:
 * which phase, which item of how many, every line of the log, how long since
 * anything moved, and which driver is turning the handle.
 *
 * It also never advertises progress it has not been told about. When a poll
 * comes back saying another driver holds the run, that is shown as exactly that
 * rather than as a stalled bar.
 */
export default class RunPanel extends Component<RunPanelAttrs> {
  /** Consecutive failed polls. A host hiccup is not a failed update. */
  private misses = 0;
  private polling = false;
  private rollingBack = false;
  /** True once we have fallen back to reading progress instead of driving it. */
  private watching = false;
  /** The HTTP status of the last failed drive, so the panel can be specific. */
  private lastStatus: number | null = null;
  /** What the last failure means and what to do next — see runState.pollOutcome. */
  private outcome = pollOutcome(null, 0);

  /** Stopped trying after PAUSE_AFTER failures (Keep trying starts again); the forum said "files going in". */
  private paused = false;
  private swapping = false;
  private stopping = false;
  /** The run Stop was pressed on: a pending "Stopping…" never carries over to another. */
  private stoppedRun: string | null = null;
  private readsFailing = false; // GET /state failing too

  /** The run the loop is following, so a new one starts with a clean slate. */
  private following: string | null = null;
  /** The version this run hands over at, kept from the first answer that says so (an Extension Manager's may not). */
  private handOver: string | null = null;
  /** The hand-over has removed Millwright: nothing on this page can drive or read the run any more. */
  private handedOver = false;
  /** Set while one failure is being checked against the hand-over, so it is asked once per failure. */
  private probed = false;
  /** The phase of the last answer, and how many failures in a row a hand-over's swap has accounted for. */
  private lastPhase: string | null = null;
  private swapWaits = 0;

  oncreate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>) {
    super.oncreate(vnode);
    this.follow();
  }

  /*
   * Checked after every redraw, not only on creation. A finished run keeps
   * this panel mounted, so the next Update arrives as a new `run` attr on the
   * SAME component — and when polling only began in oncreate, nothing polled
   * that run at all. See runState.shouldPoll.
   */
  onupdate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>) {
    super.onupdate(vnode);
    this.follow();
  }

  private follow() {
    const run = this.attrs.run;

    if (run?.id && run.id !== this.following) {
      // A different run: the last one's failures say nothing about this one.
      this.following = run.id;
      this.misses = 0;
      this.watching = false;
      this.lastStatus = null;
      this.outcome = pollOutcome(null, 0);
      this.paused = false;
      this.swapping = false;
      this.handOver = null;
      this.handedOver = false;
      this.lastPhase = null;
      this.swapWaits = 0;
    }

    this.stopping = stillStopping(this.stopping, this.stoppedRun, run);
    this.notice(run);

    if (!this.handedOver && !this.rollingBack && !this.paused && shouldPoll(run, this.polling)) {
      this.poll();
    }
  }

  /** Keeps the hand-over target, and stops the loop once the swap that removes Millwright is behind the run. */
  private notice(run: Run | null | undefined): boolean {
    if (run?.handOver) this.handOver = run.handOver;
    if (run?.phase) this.lastPhase = run.phase;

    if (!this.handedOver && handOverDone(this.handOver, run)) this.finishHandOver();

    return this.handedOver;
  }

  private finishHandOver() {
    this.handedOver = true;
    this.polling = false;
    this.attrs.onhandedover?.();
  }

  /** Millwright's page is gone with Millwright, so the button opens the Extension Manager's (reloading, for its code). */
  openExtensionManager() {
    window.location.hash = app.route('extension', { id: 'flarum-extension-manager' });
    window.location.reload();
  }

  handedOverView() {
    return (
      <div className="Millwright-run">
        <div className="Millwright-runHead">
          <h3>{app.translator.trans('ernestdefoe-millwright.admin.run.handed_over_title')}</h3>
        </div>
        <p className="Millwright-runHandedOver">
          {app.translator.trans('ernestdefoe-millwright.admin.run.handed_over', { version: this.handOver })}
        </p>
        <div className="Millwright-runActions">
          <Button className="Button Button--primary" onclick={() => this.openExtensionManager()}>
            {app.translator.trans('ernestdefoe-millwright.admin.run.open_extension_manager')}
          </Button>
        </div>
      </div>
    );
  }

  onremove() {
    // Stops the loop rescheduling itself once the page is gone.
    this.polling = false;
  }

  /** Which extensions this run is for: the names, or the first few and a count. */
  target(packages: string[]): string {
    if (packages.length <= 3) return packages.join(', ');

    return app.translator.trans(
      'ernestdefoe-millwright.admin.run.target.more',
      { shown: packages.slice(0, 2).join(', '), count: packages.length - 2 },
      true
    );
  }

  view() {
    const run = this.attrs.run;
    if (!run) return null;
    if (this.handedOver) return this.handedOverView();

    const failed = run.state === 'failed';
    const done = run.state === 'done';
    const rolled = run.state === 'rolled-back';
    const ended = done || failed || rolled;

    return (
      <div className={'Millwright-run' + (failed ? ' Millwright-run--failed' : '')}>
        {this.head(run, done, failed, rolled)}

        {!ended ? this.phases(run) : null}
        {!ended ? this.bar(run) : null}

        {rolled ? this.putBackSummary(run) : null}
        {this.reason(run, failed, rolled)}
        {this.notices(ended)}
        {this.actions(run, done, rolled, failed)}
        {this.log(run, failed || rolled)}
      </div>
    );
  }

  /** What the run is doing or did, and to which extensions. */
  head(run: Run, done: boolean, failed: boolean, rolled: boolean) {
    const mode = ['install', 'remove'].includes(run.mode) ? run.mode : 'update';
    const target = this.target(run.packages || []);

    return (
      <div className="Millwright-runHead">
        <div>
          <h3>
            {done
              ? run.changed === 0
                ? app.translator.trans('ernestdefoe-millwright.admin.run.done_nothing')
                : app.translator.trans('ernestdefoe-millwright.admin.run.done')
              : rolled
                ? app.translator.trans('ernestdefoe-millwright.admin.run.rolled_back')
                : failed
                  ? app.translator.trans('ernestdefoe-millwright.admin.run.failed')
                  : target
                    ? app.translator.trans('ernestdefoe-millwright.admin.run.target.' + mode, { packages: target })
                    : app.translator.trans('ernestdefoe-millwright.admin.run.working')}
          </h3>
          {target && (done || failed || rolled) ? <div className="Millwright-runTarget">{target}</div> : null}
        </div>
        {/* Who carries the run on: only while there is something to carry on. */}
        {this.attrs.driver && !(done || failed || rolled) ? <span className="Millwright-driver">{this.attrs.driver}</span> : null}
      </div>
    );
  }

  /** Where it stopped and why: on a failure, and on a run that undid itself. */
  /**
   * After an automatic put-back, one plain sentence first: what happened and what to do. The error below it
   * is Composer's and Flarum's own words, for whoever helps, and the outcome used to be its last line.
   */
  putBackSummary(run: Run) {
    const site = run.putBack;
    if (site !== 'answers' && site !== 'down' && site !== 'unchecked') return null;

    return (
      <div className={'Millwright-putBack is-' + site}>
        <b>{app.translator.trans('ernestdefoe-millwright.admin.run.put_back.title')}</b>{' '}
        {site === 'answers'
          ? app.translator.trans('ernestdefoe-millwright.admin.run.put_back.answers')
          : site === 'down'
            ? app.translator.trans('ernestdefoe-millwright.admin.run.put_back.down')
            : app.translator.trans('ernestdefoe-millwright.admin.run.put_back.unchecked')}
      </div>
    );
  }

  reason(run: Run, failed: boolean, rolled: boolean) {
    if (failed) {
      // Stopped by a check before anything changed (StoppedBeforeChange): nothing to undo, and not "during" a step.
      const beforeChange = run.errorStep === 'before-change';

      return (
        <div className="Millwright-error">
          <div className="Millwright-errorWhere">
            {beforeChange
              ? app.translator.trans('ernestdefoe-millwright.admin.run.stopped_before_change')
              : app.translator.trans('ernestdefoe-millwright.admin.run.failed_at', { step: whereLabel(run.errorStep) })}
          </div>
          <pre className="Millwright-errorText">{run.error}</pre>
          {/*
           * Offered on a FAILURE, not just on a finished run. The journal
           * records each move before it is made, so a half-finished apply is
           * exactly as reversible as a complete one — and this is the moment
           * somebody most needs to know that.
           */}
          {beforeChange ? null : (
            <Button className="Button" disabled={this.rollingBack} onclick={() => this.rollback()}>
              {this.rollingBack
                ? app.translator.trans('ernestdefoe-millwright.admin.run.rolling_back')
                : app.translator.trans('ernestdefoe-millwright.admin.run.roll_back')}
            </Button>
          )}
        </div>
      );
    }

    /*
     * A rolled-back run shows its reason too, and this used to be the
     * one state that did not.
     *
     * When the admin pressed the button they knew why. Now a run can undo
     * ITSELF — the site stopped answering and it put everything back — and
     * "Rolled back" on its own leaves them with a forum that works, an
     * update that vanished, and no idea which of the two is the problem.
     * The sentence names the extension and the line.
     *
     * No Roll back button here: the tree is already correct, and offering
     * to undo it again is the first thing a worried admin would press.
     */
    return rolled && run.error ? (
      <div className="Millwright-error">
        <div className="Millwright-errorWhere">
          {app.translator.trans('ernestdefoe-millwright.admin.run.failed_at', { step: whereLabel(run.errorStep) })}
        </div>
        <pre className="Millwright-errorText">{run.error}</pre>
      </div>
    ) : null;
  }

  /** What else is true of a run still going: a stall, another driver, a note from an undo. */
  notices(ended: boolean) {
    return [
      this.attrs.rollbackNote ? <div className="Millwright-next">{this.attrs.rollbackNote}</div> : null,
      this.swapping && !ended ? <div className="Millwright-next">{app.translator.trans('ernestdefoe-millwright.admin.run.swapping_now')}</div> : null,
      this.paused && !ended ? (
        <div className="Millwright-stall">
          {app.translator.trans('ernestdefoe-millwright.admin.run.poll_paused', { count: this.misses })}{' '}
          <Button className="Button Button--link" onclick={() => this.keepTrying()}>
            {app.translator.trans('ernestdefoe-millwright.admin.run.keep_trying')}
          </Button>
        </div>
      ) : null,
      this.misses > 2 && !ended && !this.paused ? (
        <div className="Millwright-stall">
          {/*
           * Says WHICH problem. A 400 or 401 here is an expired session —
           * the update is fine and a reload fixes the screen — and telling
           * somebody "nothing has moved" instead sends them looking at the
           * update.
           */}
          {this.outcome.message === 'unauthorised'
            ? app.translator.trans('ernestdefoe-millwright.admin.run.poll_unauthorised')
            : app.translator.trans('ernestdefoe-millwright.admin.run.poll_failing', { count: this.misses })}
          {this.watching ? ' ' + app.translator.trans('ernestdefoe-millwright.admin.run.watching_only', {}, true) : ''}
        </div>
      ) : null,
      this.attrs.busy && !this.paused && !ended ? (
        <div className="Millwright-stall">{app.translator.trans('ernestdefoe-millwright.admin.run.another_driver')}</div>
      ) : null,
      /*
       * Every one of these is silenced once the run has ended. "Nothing
       * has moved for a couple of minutes" is true of a failed run and
       * useless — it points somebody at a stall when the panel above already
       * says exactly what went wrong.
       */
      this.attrs.stale && !ended ? (
        <div className="Millwright-stall">{app.translator.trans('ernestdefoe-millwright.admin.run.nothing_moved')}</div>
      ) : null,
    ];
  }

  /**
   * Stop, only before any file has moved. Once a run is over, a FINISHED
   * update can be undone too, not only a failed one: "it worked, and I wish
   * it had not" is the rollback people actually need.
   *
   * But on a finished run it is the last resort, not the next step:
   * Dismiss leads, and Undo is a quiet link after it. "Put everything
   * back" sat first, as a full button, and read to a tester like a
   * cleanup of leftover files (ClaudiusH, 2026-10-07).
   */
  actions(run: Run, done: boolean, rolled: boolean, failed: boolean) {
    // Not while the files are going in: Stop could not take effect, and offering it there worries for nothing.
    if (canStop(run) && !this.swapping) {
      return (
        <div className="Millwright-runActions">
          <Button className="Button Button--link Millwright-undo" disabled={this.stopping} onclick={() => confirmStop(() => this.stop(run.id))}>
            {this.stopping ? app.translator.trans('ernestdefoe-millwright.admin.run.stopping') : app.translator.trans('ernestdefoe-millwright.admin.run.stop')}
          </Button>
        </div>
      );
    }

    return done || rolled || failed ? (
      <div className="Millwright-runActions">
        <Button className="Button" onclick={() => this.attrs.ondismiss()}>
          {app.translator.trans('ernestdefoe-millwright.admin.run.dismiss')}
        </Button>
        {/* The page still holds each changed extension's old admin code and
            version until it reloads (ClaudiusH). */}
        {done || rolled ? (
          <Button
            className="Button Button--link Millwright-undo"
            title={app.translator.trans('ernestdefoe-millwright.admin.run.reload_page_why', {}, true)}
            onclick={() => window.location.reload()}
          >
            {app.translator.trans('ernestdefoe-millwright.admin.run.reload_page')}
          </Button>
        ) : null}
        {done ? (
          <Button className="Button Button--link Millwright-undo" disabled={this.rollingBack} onclick={() => this.confirmRollback(run)}>
            {this.rollingBack
              ? app.translator.trans('ernestdefoe-millwright.admin.run.rolling_back')
              : app.translator.trans('ernestdefoe-millwright.admin.run.roll_back')}
          </Button>
        ) : null}
      </div>
    ) : null;
  }

  /**
   * The step-by-step log, for the curious: the phases and the bar above
   * already say what is happening (ClaudiusH, 2026-10-09). Open on a
   * failure, where it is the evidence.
   */
  log(run: Run, open: boolean) {
    return (
      <details className="Millwright-details" open={open}>
        <summary>{app.translator.trans('ernestdefoe-millwright.admin.run.details')}</summary>
        <ol className="Millwright-log">
          {(run.log || []).map((line, i) => (
            <li key={i}>{line}</li>
          ))}
        </ol>
      </details>
    );
  }

  /**
   * A removal only takes things away (it resolves with
   * `--no-update-with-dependencies`), so it has no Downloading step. Shown and
   * then skipped, it read as something that had gone wrong (ClaudiusH,
   * 2026-10-13).
   */
  shownPhases(run: Run): string[] {
    return run.mode === 'remove' ? PHASES.filter((p) => p !== 'fetch') : PHASES;
  }

  phases(run: Run) {
    const shown = this.shownPhases(run);
    // Where the run is, in the list as shown; a hidden phase counts as passed.
    const at = shown.indexOf(run.phase) === -1 ? shown.indexOf('apply') : shown.indexOf(run.phase);

    // How far through the current phase, which fills its own segment.
    const total = (run.items || []).length;
    const fill = total ? Math.round((Math.min(run.index, total) / total) * 100) : 0;

    /*
     * One bar in sections, not a row of pills. Pills read as tags or tabs
     * (ClaudiusH); a tracker whose sections complete says where the run is and
     * how much is left. The current section fills as its steps finish, which
     * replaces the separate thin bar that used to sit under it.
     */
    return (
      <ol className="Millwright-phases" aria-label={app.translator.trans('ernestdefoe-millwright.admin.run.phases_label', {}, true)}>
        {shown.map((p, i) => {
          const state = i < at ? 'done' : i === at ? 'now' : 'next';

          return (
            <li
              key={p}
              className={'Millwright-phase is-' + state}
              aria-current={state === 'now' ? 'step' : undefined}
              style={state === 'now' ? { '--mw-fill': fill + '%' } : undefined}
            >
              <span className="Millwright-phaseMark" aria-hidden="true">
                {state === 'done' ? <i className="fas fa-check" /> : state === 'now' ? <i className="fas fa-circle-notch fa-spin" /> : i + 1}
              </span>
              <span className="Millwright-phaseLabel">{app.translator.trans('ernestdefoe-millwright.admin.run.phases.' + p)}</span>
            </li>
          );
        })}
      </ol>
    );
  }

  bar(run: Run) {
    const total = (run.items || []).length;
    const item = total ? stepLabel(run.items[Math.min(run.index, total - 1)]) : null;

    return (
      <div className="Millwright-progress">
        {/*
         * The item's own name, not "step 3 of 7". A package name tells you
         * what is being touched right now; a number tells you nothing you can
         * act on if it stops.
         */}
        <div className="Millwright-progressText">
          {/*
           * "Asking Composer what this involves" is the PLAN phase's
           * sentence. Every phase starts with no items for a moment, and it
           * used to say that during the download, the swap and the finish too.
           */}
          {total
            ? app.translator.trans('ernestdefoe-millwright.admin.run.working_on', { item, index: Math.min(run.index + 1, total), total })
            : run.phase === 'plan'
              ? app.translator.trans('ernestdefoe-millwright.admin.run.working_out')
              : null}
        </div>
      </div>
    );
  }

  poll() {
    if (this.polling) return;
    this.polling = true;
    this.tick();
  }

  /**
   * Driving the run and WATCHING it are two different jobs, and only
   * one of them is this panel's reason to exist.
   *
   * /millwright/step is a POST: it takes the lock and does an item. When
   * it fails — an expired session, a proxy that strips the write, a host
   * that 502s under a Composer install — the panel used to show nothing
   * at all, frozen on whatever it had when it mounted, while the queue
   * worker carried the update to completion behind it. Ernest watched
   * exactly that happen twice: "it stayed on the first step the whole
   * time", on a run that had in fact finished.
   *
   * /millwright/state is a GET that does not take the run's lock (the forum
   * may still settle a stopped swap or carry an idle run on around any
   * request). So when we cannot drive, we watch, and the screen says so.
   */
  tick() {
    if (!this.polling) return;

    app
      .request<StepPayload>({
        method: 'POST',
        url: apiUrl() + '/millwright/step',
        // A failed poll is counted and, after a few, explained in the panel
        // itself; an alert for each one would stack up every couple of seconds.
        errorHandler: () => {},
      })
      .then((data) => {
        this.misses = 0;
        this.swapWaits = 0;
        this.swapping = false;
        this.attrs.onprogress(data);

        if (this.notice(data.run)) {
          m.redraw();
          return;
        }

        if (data.idle) {
          this.polling = false;
          this.attrs.ondone(data.run);
          return;
        }

        m.redraw();
        setTimeout(() => this.tick(), 1500);
      })
      .catch((e: RequestError) => this.missed(e));
  }

  /** A failed poll is never a failed update: the run's state is on disk, and the next call picks up from it. */
  private missed(e: RequestError) {
    if (
      isSwappingAnswer(e?.status ?? null, errorPayload(e), e?.xhr?.getResponseHeader('X-Millwright') ?? null) ||
      handOverSwapGap(this.handOver, this.lastPhase, this.swapWaits++)
    ) {
      this.swapping = true;
      m.redraw();
      setTimeout(() => this.tick(), 1500);
      return;
    }

    this.swapping = false;

    // During a hand-over, failures that keep coming may mean Millwright is gone: ask a route only Millwright has.
    if (this.handOver && this.misses >= 2 && !this.probed) {
      this.probed = true;
      app
        .request({ method: 'GET', url: apiUrl() + '/millwright/config', errorHandler: () => {} })
        .then(() => this.missed(e))
        .catch((p: RequestError) => {
          if (millwrightGone(this.handOver, p?.status, this.misses + 1)) {
            this.finishHandOver();
            m.redraw();
            return;
          }
          this.missed(e);
        });
      return;
    }
    this.probed = false;

    this.misses++;
    this.lastStatus = e?.status ?? null;
    this.outcome = pollOutcome(this.lastStatus, this.misses, this.readsFailing);

    if (this.outcome.action === 'pause') {
      // Said on screen, with Keep trying: never "continuing" silently.
      this.polling = false;
      this.paused = true;
      m.redraw();
      return;
    }

    this.watch();
  }

  /**
   * Read-only progress, for when we cannot drive.
   *
   * Keeps polling on the same backoff so a transient failure recovers into
   * driving again by itself.
   */
  private watch() {
    app
      .request<StatePayload>({ method: 'GET', url: apiUrl() + '/millwright/state', errorHandler: () => {} })
      .then((data) => {
        this.watching = true;
        this.readsFailing = false;

        if (data.run) {
          this.attrs.onprogress({ run: data.run, busy: true, stale: data.runIsStale });

          if (this.notice(data.run)) {
            m.redraw();
            return;
          }

          if (runIsOver(data.run)) {
            this.polling = false;
            this.attrs.ondone(data.run);
            m.redraw();

            return;
          }
        }

        m.redraw();
        setTimeout(() => this.tick(), this.outcome.delayMs);
      })
      .catch(() => {
        // Both endpoints unreachable. Now it really is a connectivity problem.
        this.readsFailing = true;
        m.redraw();
        setTimeout(() => this.tick(), this.outcome.delayMs);
      });
  }

  keepTrying() {
    this.paused = false;
    this.misses = 0;
    this.outcome = pollOutcome(null, 0);
    this.poll();
  }

  stop(runId: string) {
    this.stopping = true;
    this.stoppedRun = runId;
    m.redraw();
    stopRun(runId)
      .then((data) => {
        this.stopping = !!(data as { stopping?: boolean }).stopping && !runIsOver(data.run); // the next step stops it
        this.attrs.onprogress(data);

        if (runIsOver(data.run)) {
          this.polling = false;
          this.attrs.ondone(data.run);
        }
        m.redraw();
      })
      .catch(() => {
        this.stopping = false;
        m.redraw();
      });
  }

  /** Undoing a run that worked is asked for, and says whether the database goes back too. */
  confirmRollback(run: Run) {
    const count = run.migrations?.length || 0;

    confirmAction({
      title: app.translator.trans('ernestdefoe-millwright.admin.run.roll_back'),
      message: count
        ? app.translator.trans('ernestdefoe-millwright.admin.run.roll_back_confirm_db', { count })
        : app.translator.trans('ernestdefoe-millwright.admin.run.roll_back_confirm'),
      confirmText: app.translator.trans('ernestdefoe-millwright.admin.run.roll_back'),
      danger: true,
      onconfirm: () => this.rollback(),
    });
  }

  rollback() {
    this.rollingBack = true;
    this.polling = false;
    m.redraw();

    app
      .request<RollbackPayload>({
        method: 'POST',
        url: apiUrl() + '/millwright/rollback',
        errorHandler: alertError('ernestdefoe-millwright.admin.run.rollback_failed'),
      })
      .then((data) => {
        this.rollingBack = false;
        this.attrs.onrollback(data);
        m.redraw();
      })
      .catch(() => {
        this.rollingBack = false;
        m.redraw();
      });
  }
}
