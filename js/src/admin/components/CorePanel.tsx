import app from 'flarum/admin/app';
import apiUrl from '../apiUrl';
import type { CompatPayload, CorePayload, CoreRow, Preflight, Verdict } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import { confirmAction } from './ConfirmModal';

interface CoreAttrs extends ComponentAttrs {
  starting: boolean;
  /** When the page's update check last ran; a new one means this panel asks again. */
  checkedAt: number | null;
  /*
   * NOT `onupdate`. That is one of Mithril's component lifecycle hooks, so an
   * attr by that name is called by Mithril on every redraw — with a vnode, not a
   * package list. A core update would have started every time the page repainted.
   * `oninit`, `oncreate`, `onbeforeupdate`, `onupdate`, `onbeforeremove` and
   * `onremove` are all spoken for; a callback attr must avoid the whole set.
   */
  onbegin: (packages: string[], handOver: boolean, prerelease: boolean) => void;
}

type Offer = { from: string; to: string };

/** "beta" or "release candidate", for the pre-release button. */
export function stabilityOf(version: string): 'beta' | 'rc' {
  return /rc/i.test(version) ? 'rc' : 'beta';
}

/** Asked in batches, because each one can cost an outbound call. */
const BATCH = 12;

/**
 * Flarum itself.
 *
 * Updating core is the one operation whose blast radius is the whole forum,
 * so the question "what would this do to my extensions" is answered before
 * anything is pressed, per extension, by name. Composer's answer to the same
 * question is a refusal at the end of a long wait, written in package
 * constraints, from which somebody has to work out which of their thirty
 * extensions is the problem.
 *
 * The pre-flight arrives in two parts and this is not an optimisation. The
 * cheap half — does the version you ALREADY have declare support — is in
 * composer.lock and is instant for any number of extensions. The rest costs one
 * HTTP call each: 58 of them took 28 seconds in a single request when this was
 * first built, which is the very failure the extension exists to prevent.
 */
export default class CorePanel extends Component<CoreAttrs> {
  private loading = true;
  private current: string | null = null;
  private newest: Offer | null = null;
  /** The newest beta or RC, offered beside the stable release (it replaced the nightly build). */
  private prerelease: Offer | null = null;
  /** The target the pre-flight is for: the stable release, or the pre-release once that is chosen. */
  private selected: string | null = null;
  /** A button pressed before its pre-flight had finished; it asks as soon as it has. */
  private wanted: { target: string; prerelease: boolean } | null = null;
  private preflight: Preflight | null = null;
  private checking = false;
  private failed = false;
  private seenCheck: number | null = null;
  /** On Flarum 2.1 already, with Millwright still here: the hand-over has no Flarum update to ride along with. */
  private handOverNow = false;

  oninit(vnode: Mithril.Vnode<CoreAttrs, this>) {
    super.oninit(vnode);
    this.seenCheck = this.attrs.checkedAt;
    this.load();
  }

  /*
   * Asks again after every check. This panel loads once, so "Check now" found
   * Flarum 2.0.1 in the line above while this box still said no newer Flarum had
   * been published, until a reload (ClaudiusH, 2026-10-14).
   */
  onupdate() {
    if (this.attrs.checkedAt === this.seenCheck) return;
    this.seenCheck = this.attrs.checkedAt;
    this.load();
  }

  /**
   * .filter(Boolean), because a `null` child counts as an unkeyed
   * vnode and Mithril refuses a children list that mixes keyed and
   * unkeyed. Both of these return null in ordinary situations —
   * summary() before the pre-flight arrives, rows() when nothing is
   * blocked — so the unfiltered array threw during view exactly when a
   * newer Flarum existed, which is the only time anyone opens this
   * panel. Nothing here is keyed now, which is the durable half of the
   * fix.
   *
   * Two choices when both exist: the newest stable release as the main
   * button, and the newest beta or RC in its own row below, where the
   * nightly build used to be (Ernest, 2026-12-06). The pre-flight shows
   * for whichever is chosen; the stable one first.
   */
  view() {
    if (this.loading) return <div className="Millwright-core">{app.translator.trans('ernestdefoe-millwright.admin.updater.core.loading')}</div>;

    return (
      <div className="Millwright-core">
        <div className="Millwright-coreHead">
          <div>
            <div className="Millwright-coreTitle">{app.translator.trans('ernestdefoe-millwright.admin.updater.flarum')}</div>
            <div className="Millwright-corenow">
              {app.translator.trans('ernestdefoe-millwright.admin.updater.core.running', { version: this.current })}
            </div>
          </div>
          {this.newest ? (
            <Button
              className="Button Button--primary"
              disabled={this.attrs.starting || this.blockedFor(this.newest.to)}
              onclick={() => this.choose(this.newest!.to, false)}
            >
              {app.translator.trans('ernestdefoe-millwright.admin.updater.core.update_to', { version: this.newest.to })}
            </Button>
          ) : null}
        </div>

        {this.failed ? (
          <Alert type="error" dismissible={false} className="Millwright-alert">
            {app.translator.trans('ernestdefoe-millwright.admin.updater.core.failed')}
          </Alert>
        ) : null}

        {/* "No newer Flarum" is only true when there is no newer stable release AND no newer beta or RC. */}
        {!this.newest ? (
          <div className="Millwright-coreNote">
            {this.prerelease
              ? app.translator.trans('ernestdefoe-millwright.admin.updater.core.current_prerelease', { version: this.prerelease.to })
              : app.translator.trans('ernestdefoe-millwright.admin.updater.core.current')}
          </div>
        ) : null}
        {this.handOverNow ? this.handOverRow() : null}
        {[this.summary(), this.rows()].filter(Boolean)}

        {this.prerelease ? this.prereleaseRow(this.prerelease) : null}
      </div>
    );
  }

  prereleaseRow(pre: Offer) {
    const stability = app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.stability_' + stabilityOf(pre.to));

    return (
      <div className="Millwright-corePrerelease">
        <div>
          <b>{app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.title')}</b>{' '}
          {app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.help')}
        </div>
        <Button className="Button" disabled={this.attrs.starting || this.blockedFor(pre.to)} onclick={() => this.choose(pre.to, true)}>
          {app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.button', { version: pre.to, stability })}
        </Button>
      </div>
    );
  }

  /**
   * A button asks once the pre-flight for ITS version has answered: what comes along, the hand-over and what
   * is blocked all depend on the target. Pressing the other button first moves the pre-flight to it.
   */
  choose(target: string, prerelease: boolean) {
    const p = this.preflight;

    if (p && p.target === target && !(p.pending || []).length) {
      this.wanted = null;
      if (!this.blockedFor(target)) this.begin(prerelease);
      return;
    }

    this.wanted = { target, prerelease };
    if (this.selected !== target) {
      this.selected = target;
      this.preflight = null;
      this.runPreflight(target);
    }
  }

  /** Called whenever a pre-flight finishes resolving: a button pressed while it ran asks now. */
  settled() {
    const w = this.wanted;
    if (w && this.preflight?.target === w.target && !(this.preflight.pending || []).length) this.choose(w.target, w.prerelease);
  }

  /**
   * The blocking case is stated as a consequence, not as a count. "3
   * extensions" is a number; "these three have no release that works with
   * Flarum 2.1, so the upgrade would be refused" is something somebody can
   * act on — and it is why the button above is disabled.
   */
  summary() {
    const p = this.preflight;
    if (!p) return null;

    const blocked = this.blocked();
    const updating = p.updating || 0;
    const pending = (p.pending || []).length;
    const overrides = p.overrides || [];
    const subclasses = p.subclasses || [];

    return (
      <div className="Millwright-coreSummary">
        {blocked > 0 ? (
          <div className="Millwright-coreBlocked">
            {app.translator.trans('ernestdefoe-millwright.admin.updater.core.blocked', { count: blocked, version: p.target })}
          </div>
        ) : null}
        {/*
         * In place of "every extension works": their require says yes, and
         * irmmr/flarum-ext-rtl's frozen copy of LessCompiler still took a forum
         * down on Flarum 2.0.2 (ClaudiusH, 2026-10-18). A warning, not a block.
         */}
        {overrides.length ? (
          <div className="Millwright-coreOverrides">
            {app.translator.trans('ernestdefoe-millwright.admin.updater.core.overrides', { count: overrides.length, version: p.target })}
            <ul>
              {overrides.map((o) => (
                <li>
                  <b>{o.package}</b>{' '}
                  {app.translator.trans('ernestdefoe-millwright.admin.updater.core.row_overrides', { classes: <code>{o.classes.join(', ')}</code> })}
                </li>
              ))}
            </ul>
          </div>
        ) : null}
        {/*
         * Extensions built on Flarum's own classes. Their require can say yes while the new Flarum has changed
         * what they call (irmmr/flarum-ext-rtl on 2.1 broke every stylesheet). Named before anything is pressed;
         * the update itself checks them against the new Flarum and stops, with nothing changed, if one would break.
         */}
        {subclasses.length ? (
          <div className="Millwright-coreOverrides">
            {app.translator.trans('ernestdefoe-millwright.admin.updater.core.subclasses', { count: subclasses.length, version: p.target })}
            <ul>
              {subclasses.map((o) => (
                <li>
                  <b>{o.package}</b>{' '}
                  {app.translator.trans('ernestdefoe-millwright.admin.updater.core.row_subclasses', { classes: <code>{o.classes.join(', ')}</code> })}
                </li>
              ))}
            </ul>
          </div>
        ) : null}
        {blocked > 0 || overrides.length ? null : pending === 0 ? (
          <div className="Millwright-coreClear">
            {/* Beside the list above, "works" would contradict it: say only what the requirements say. */}
            {subclasses.length
              ? app.translator.trans('ernestdefoe-millwright.admin.updater.core.clear_with_subclasses', { version: p.target })
              : app.translator.trans('ernestdefoe-millwright.admin.updater.core.clear', { version: p.target })}
          </div>
        ) : null}

        {p.handOver ? (
          <div className="Millwright-coreHandOver">
            {app.translator.trans('ernestdefoe-millwright.admin.updater.core.hand_over', { version: p.target })}
          </div>
        ) : null}
        {updating > 0 ? <div>{app.translator.trans('ernestdefoe-millwright.admin.updater.core.updating_too', { count: updating })}</div> : null}
        {pending > 0 ? (
          <div className="Millwright-coreChecking">
            {app.translator.trans('ernestdefoe-millwright.admin.updater.core.checking', { count: pending })}
          </div>
        ) : null}
      </div>
    );
  }

  rows() {
    const rows: CoreRow[] = this.preflight?.verdicts || [];

    // Only the ones that are not simply fine. A wall of "ready" is not an answer
    // to "what stops me", and there are fifty-eight of them on this forum.
    const interesting = rows.filter((r) => r.state !== 'ready');

    if (interesting.length === 0) return null;

    return (
      <ul className="Millwright-coreRows">
        {interesting.map((r) => (
          <li key={r.package} className={'Millwright-coreRow is-' + r.state}>
            <span className="Millwright-corePkg">{r.package}</span>
            <span className="Millwright-coreState">
              {r.state === 'blocked'
                ? app.translator.trans('ernestdefoe-millwright.admin.updater.core.row_blocked', { requires: r.requires || '?' })
                : /*
                   * Before "will update to": the compat verdict names the newest STABLE release that
                   * supports the new core, which can be the very version that core refuses (fof/pwa
                   * 2.0.1 on 2.1.0-beta.3). The resolve picks the release.
                   */
                  r.conflict
                  ? app.translator.trans('ernestdefoe-millwright.admin.updater.core.row_conflict', {
                      version: this.preflight?.target,
                      conflict: r.conflict,
                    })
                  : r.state === 'needs-update'
                    ? app.translator.trans('ernestdefoe-millwright.admin.updater.core.row_updating', { version: r.to || '?' })
                    : app.translator.trans('ernestdefoe-millwright.admin.updater.core.row_unknown')}
            </span>
          </li>
        ))}
      </ul>
    );
  }

  /**
   * A hand-over removes Millwright itself and a pre-release can break a live forum, so both are confirmed
   * first; any other core update starts at once, as before.
   */
  begin(prerelease: boolean) {
    const p = this.preflight;
    if (!p) return;

    const handOver = !!p.handOver;

    if (!handOver && !prerelease) {
      this.attrs.onbegin(this.packagesToUpdate(), false, false);
      return;
    }

    const label = prerelease
      ? app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.button', {
          version: p.target,
          stability: app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.stability_' + stabilityOf(p.target)),
        })
      : app.translator.trans('ernestdefoe-millwright.admin.updater.core.update_to', { version: p.target });

    confirmAction({
      title: label,
      message: [
        prerelease ? <p>{app.translator.trans('ernestdefoe-millwright.admin.updater.core.prerelease.confirm', { version: p.target })}</p> : null,
        handOver ? <p>{app.translator.trans('ernestdefoe-millwright.admin.updater.core.hand_over_confirm', { version: p.target })}</p> : null,
      ].filter(Boolean),
      confirmText: label,
      onconfirm: () => this.attrs.onbegin(this.packagesToUpdate(), handOver, prerelease),
    });
  }

  /**
   * Flarum 2.1 is here and Millwright still is (Flarum updated by hand, or Flarum 2.0's own Extension Manager was
   * beside it): "No newer Flarum" alone left nothing to do (Claudius, discuss.flarum.org d/40745).
   */
  handOverRow() {
    const label = app.translator.trans('ernestdefoe-millwright.admin.updater.core.hand_over_now_button');

    return (
      <div className="Millwright-coreHandOver Millwright-coreHandOver--now">
        <p>{app.translator.trans('ernestdefoe-millwright.admin.updater.core.hand_over_now', { version: this.current })}</p>
        <Button
          className="Button Button--primary"
          disabled={this.attrs.starting}
          onclick={() =>
            confirmAction({
              title: label,
              message: <p>{app.translator.trans('ernestdefoe-millwright.admin.updater.core.hand_over_now_confirm')}</p>,
              confirmText: label,
              onconfirm: () => this.attrs.onbegin(['flarum/extension-manager', 'ernestdefoe/millwright'], true, false),
            })
          }
        >
          {label}
        </Button>
      </div>
    );
  }

  /** Blocked extensions, for the version the pre-flight is about. */
  blockedFor(target: string): boolean {
    return this.preflight?.target === target && this.blocked() > 0;
  }

  blocked(): number {
    return this.preflight?.blocked || 0;
  }

  /**
   * Core AND every extension that needs to move, resolved together in one
   * request. Updating core alone would leave Composer refusing, because the
   * extensions still on disk pin the old version — and updating them one at a
   * time afterwards means a forum that is broken in between.
   */
  packagesToUpdate(): string[] {
    const rows: CoreRow[] = this.preflight?.verdicts || [];

    return ['flarum/core', ...rows.filter((r) => r.state === 'needs-update').map((r) => r.package)];
  }

  load() {
    app
      .request<CorePayload>({ method: 'GET', url: apiUrl() + '/millwright/core' })
      .then((data) => {
        this.failed = false;
        this.current = data.current;
        this.newest = data.newest || null;
        this.prerelease = data.prerelease || null;
        this.handOverNow = !!data.handOverNow;
        // The stable release first; the pre-release when it is the only choice.
        this.selected = this.newest?.to || this.prerelease?.to || null;
        // A pre-flight belongs to the version it was run against.
        if (this.selected !== this.preflight?.target) this.preflight = null;
        this.loading = false;
        m.redraw();

        // Only worth a pre-flight when there is something to fly to.
        if (this.selected) this.runPreflight(this.selected);
      })
      .catch(() => {
        this.loading = false;
        this.failed = true;
        m.redraw();
      });
  }

  runPreflight(target: string) {
    app
      .request<CorePayload>({
        method: 'GET',
        url: apiUrl() + '/millwright/core?target=' + encodeURIComponent(target),
      })
      .then((data) => {
        // A late answer for a version no longer chosen is dropped.
        if (target !== this.selected) return;
        this.preflight = data.preflight;
        m.redraw();

        const pending: string[] = this.preflight?.pending || [];
        if (pending.length) this.resolve(pending, target);
        else this.settled();
      })
      .catch(() => {
        this.failed = true;
        m.redraw();
      });
  }

  /** One batch at a time, so no single request can cause a burst of outbound calls. */
  resolve(pending: string[], target: string) {
    if (target !== this.selected) return;

    if (pending.length === 0) {
      this.checking = false;
      m.redraw();
      this.settled();
      return;
    }

    this.checking = true;
    const batch = pending.slice(0, BATCH);
    const rest = pending.slice(BATCH);

    app
      .request<CompatPayload>({
        method: 'POST',
        url: apiUrl() + '/millwright/discover/compat',
        body: { packages: batch, core: target },
      })
      .then((data) => {
        this.applyVerdicts(data.verdicts || {});
        if (this.preflight) this.preflight.pending = rest;
        m.redraw();
        this.resolve(rest, target);
      })
      .catch(() => {
        /*
         * The rows already answered stay. Failing to reach Packagist for one
         * batch is not a reason to throw away the fifty extensions the lock
         * already cleared — those answers cost nothing and are still true.
         */
        this.checking = false;
        if (this.preflight) this.preflight.pending = [];
        m.redraw();
        this.settled();
      });
  }

  applyVerdicts(verdicts: Record<string, Verdict>) {
    const preflight = this.preflight;
    if (!preflight) return;

    const rows = preflight.verdicts || [];

    rows.forEach((r) => {
      const v = verdicts[r.package];
      if (!v) return;

      if (v.compatible === true) {
        r.state = 'needs-update';
        r.to = v.version;
      } else if (v.compatible === false) {
        r.state = 'blocked';
        r.requires = v.requires || r.requires;
      }
      // null stays unknown — not on Packagist is not the same as incompatible.
    });

    const order: Record<string, number> = { blocked: 0, unknown: 1, 'needs-update': 2, ready: 3 };
    rows.sort((a, b) => order[a.state] - order[b.state] || a.package.localeCompare(b.package));

    preflight.blocked = rows.filter((r) => r.state === 'blocked').length;
    preflight.updating = rows.filter((r) => r.state === 'needs-update').length;
  }
}
