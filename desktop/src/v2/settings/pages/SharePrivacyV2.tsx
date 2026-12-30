// Settings › Screen-share privacy in the new look (the v1.8.1 headline), with today's data and rules
// (PrivacySettings.tsx): "Hide from screen sharing" and what this computer says about it now, the last check, the
// meeting apps and Zoom's one setting on a Mac, showing EchoLedger in a share for 10 minutes, "Hide EchoLedger windows",
// moving to the other display, the one-window tip and the honest limits, and diagnostics. Its sub-page "Check
// screen-share privacy" shows the captured screen next to what you see, in one plain line, and on a Mac the test with
// the phone per meeting app. The captured picture lives in the page's state only and goes when the page closes.
// Names: docs/DESIGN_SYSTEM.md "Screen-share privacy names" (never "overlay").
import { useEffect, useRef, useState } from "react";
import { api, errorMessage, type MeetingApp, type MeetingAppRow, type OldWindowsSharing, type PinnedWindow, type Settings, type ShareCheckView, type ShareHiding } from "../../../lib/ipc";
import { demoLeft, resultLine, summary, usePrivacyStatus } from "../../../lib/privacy";
import { setting } from "../../../lib/settingsRegistry";
import { prettyShortcut } from "../../../lib/format";
import { useCopied } from "../../../views/main/SettingsControls";
import { PrivacyBadgeView } from "../../../components/PrivacyBadge";
import { SHOW_FROM_BADGE, ShareLine, ShareToggle, mainShareValue, pinnedValue, usePrivacyV2, useShareToggle, useWindowShare } from "../../../components/ShareVisibility";
import {
  APPLIES_NEXT_CALL, ALWAYS_SHOWN, ALWAYS_SHOWN_VALUE, AFTER_CALL_ALWAYS, MAIN_DURING_CALLS, SHARE_ANCHOR, TOGGLED_WINDOWS, GUIDED_ALONE, HIDDEN_WHILE_SHARING, LIVE_TRANSLATE_SUBTITLE, SHARE_PRIVACY_LEAD, shareFootnote, LIMITS, LINE_FIX_LABEL, ONE_WINDOW_TIP, OPEN_SYSTEM_SETTINGS, ZOOM_SETTING,
  displaysValue, hiddenReason, hiddenValue, lastCheckValue, statusValue, useCountdown, versionLine,
} from "../../../views/main/PrivacySettings";
import { Badge, Button, Card, Icons, List, ListRow } from "../../components";
import { Group, LinkSetting, SelectSetting, SwitchSetting, type Patch } from "./rows";
import { MainHideControl } from "./MainHideControl";
import { t, tc } from "../../../i18n";

/** A status line's fix: the system's settings, or hiding the windows again. */
function LineFix({ fix }: { fix: "open_settings" | "hide_again" }) {
  const [problem, setProblem] = useState<string | null>(null);
  const press = () => {
    setProblem(null);
    const done = fix === "open_settings" ? api.openPrivacySettings("screen") : api.privacyHideAgain();
    void done.catch((e) => setProblem(errorMessage(e)));
  };
  return (
    <>
      <Button size="sm" onClick={press}>{t(LINE_FIX_LABEL[fix])}</Button>
      {problem && <span className="el-field__error" role="alert">{problem}</span>}
    </>
  );
}

export function SharePrivacyPageV2({ settings, patch, onCheck }: { settings: Settings; patch: Patch; onCheck: () => void }) {
  const status = usePrivacyStatus();
  const privacyV2 = usePrivacyV2();
  // In a call the switch applies from the next one (a call keeps it as it started).
  const [mainView] = useWindowShare("main");
  const [copied, copy] = useCopied();
  const [moved, setMoved] = useState(false);
  const [zoomOpen, setZoomOpen] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const demoSeconds = useCountdown(status?.demoSecondsLeft ?? null);
  const mac = status?.platform === "macos";
  const windows = status?.platform === "windows";
  const value = status ? statusValue(status, demoSeconds) : null;
  const hidden = hiddenValue(status);
  const barHolds = hiddenReason(status) === "share_bar";
  const shortcut = settings.shortcuts.hide_all ? prettyShortcut(settings.shortcuts.hide_all, status?.platform ?? "windows") : t("No shortcut");
  const lines = status?.lines ?? [];
  const act = (done: Promise<unknown>, after?: () => void) => {
    setProblem(null);
    void done.then(() => after?.()).catch((e) => setProblem(errorMessage(e)));
  };

  return (
    <div className="el-settings-v2" data-testid="share-privacy">
      <div className="el-share-top"><p className="el-secondary"><bdi>{t(SHARE_PRIVACY_LEAD)}</bdi></p></div>
      <Group footer={<p data-testid="share-privacy-footnote"><bdi>{shareFootnote(status?.platform, privacyV2, { permission: status?.permission, shareOneWindow: settings.shareOneWindow }, settings.hideFromSharing !== "off", !!mainView?.inCall)}</bdi></p>}>
        {privacyV2 ? (
          <>
            {/* V23-11: the account's switch first; it decides the four windows' default during calls only. */}
            <SwitchSetting id="share_privacy.calls" on={settings.hideFromSharing !== "off"} onChange={(on) => void patch({ hideFromSharing: on ? "all" : "off" })} metaLines={2}
              hint={mainView?.inCall ? `${t(APPLIES_NEXT_CALL)} ${setting("share_privacy.calls").description ?? ""}` : undefined} />
            {TOGGLED_WINDOWS.map((which) => <WindowShareRow key={which} which={which} accountPrivate={settings.hideFromSharing !== "off"} />)}
            <ListRow compact anchor="share_privacy.main_timed" title={setting("share_privacy.main_timed").title} value={mainShareValue(status, new Date(), mainView)} control={<MainHideControl status={status} />} />
            <ListRow compact anchor="share_privacy.after_call" title={setting("share_privacy.after_call").title} meta={t(AFTER_CALL_ALWAYS.subtitle)} value={t(ALWAYS_SHOWN_VALUE)} />
            <ListRow compact anchor={ALWAYS_SHOWN.dictation.id} title={setting(ALWAYS_SHOWN.dictation.id).title} meta={t(ALWAYS_SHOWN.dictation.subtitle)} value={t(ALWAYS_SHOWN_VALUE)} />
          </>
        ) : (
          <>
            <ListRow compact anchor="share_privacy.main" title={setting("share_privacy.main").title} value={mainShareValue(status, new Date(), mainView)} control={<MainHideControl status={status} />} />
            {Object.values(ALWAYS_SHOWN).map((row) => <ListRow key={row.id} compact anchor={row.id} title={setting(row.id).title} meta={t(row.subtitle)} value={t(ALWAYS_SHOWN_VALUE)} />)}
            <LegacyPinnedRow which="card" />
            <LegacyPinnedRow which="captions" />
          </>
        )}
        {/* With the flag Live Translate follows the account's switch above (one setting), so it has no row of its own. */}
        {!privacyV2 && (
          <SelectSetting<ShareHiding> id="share_privacy.hiding" value={settings.hideFromSharing === "off" ? "off" : "all"} onChange={(v) => void patch({ hideFromSharing: v })}
            meta={t(LIVE_TRANSLATE_SUBTITLE[settings.hideFromSharing === "off" ? "shown" : "hidden"])} />
        )}
        {privacyV2 && <LearnMoreRow />}
      </Group>
      <Group footer={lines.length ? (
        <div className="el-privacy-lines" role="status">
          {lines.map((l) => (
            <p key={l.text} className={l.warning ? "el-privacy-line el-privacy-line--warning" : "el-privacy-line"}>
              {l.warning && <Icons.WarningIcon />}<span>{l.text}</span>{l.fix && <LineFix fix={l.fix} />}
            </p>
          ))}
        </div>
      ) : undefined}>
        {/* Status and its badge speak for the call windows, never the main window, which has its own row (BA-15). */}
        <ListRow compact anchor="share_privacy.status" title={setting("share_privacy.status").title} meta={t("The windows you use during calls")}
          value={value ? <span className={value.tone ? "el-privacy-value el-privacy-value--warning" : "el-privacy-value"}>{value.text}</span> : undefined}
          control={status ? <PrivacyBadgeView badge={status.badge} compact /> : undefined} />
        {windows && status?.oldWindows && (
          <SelectSetting<OldWindowsSharing> id="share_privacy.old_windows" value={settings.oldWindowsSharing} onChange={(v) => void patch({ oldWindowsSharing: v })} />
        )}
      </Group>

      <Group title={t("Check")}>
        <LinkSetting id="share_privacy.check" value={lastCheckValue(status?.lastCheck?.result ?? null, status?.lastCheck?.at ?? null, new Date(), status?.lastCheck?.reason ?? null)} onOpen={onCheck} />
      </Group>

      {mac && status && (
        <Group title={t("Meeting apps")} footer={<p>{t("Each app captures your screen its own way. A 1-minute test with your phone tells you for sure.")}</p>}>
          {status.apps.filter((a) => a.version || a.app === "meet").map((a) => <AppRow key={a.app} row={a} />)}
          {status.zoomInstalled && (
            <>
              <ListRow compact anchor="share_privacy.zoom" title={setting("share_privacy.zoom").title} value={tc(":count setting|:count settings", 1)} expanded={zoomOpen} chevron onClick={() => setZoomOpen((o) => !o)} />
              {zoomOpen && <li className="el-row el-row--compact el-row--note" data-testid="zoom-steps"><p className="el-secondary">{t(ZOOM_SETTING)}</p></li>}
            </>
          )}
          {/* The registry's own line ("EchoLedger stays on screen when you share your whole screen.") is true only while this
              is on; off, the private windows leave the screen (privacy/watch.rs should_hide). */}
          <SwitchSetting id="share_privacy.one_window" on={settings.shareOneWindow} onChange={(v) => void patch({ shareOneWindow: v })} metaLines={2}
            hint={t("With this on, EchoLedger stays on screen even when you share your whole screen.")} />
        </Group>
      )}

      <Group title={t("Sharing")} footer={<>
        {barHolds && <p role="status" data-testid="back-after-share">{t(HIDDEN_WHILE_SHARING)}</p>}
        <p>{t(ONE_WINDOW_TIP)}</p><p>{t(LIMITS)}</p>
        {problem && <p className="el-field__error" role="alert">{problem}</p>}
      </>}>
        <ListRow compact anchor="share_privacy.demo" title={demoSeconds ? t("Hide from screen share again") : setting("share_privacy.demo").title}
          value={demoSeconds ? demoLeft(demoSeconds) ?? undefined : undefined} disabled={settings.hideFromSharing === "off"}
          onClick={() => act(api.privacyShowInShares(demoSeconds ? 0 : 10))} />
        <ListRow compact anchor="share_privacy.hide_all" title={setting("share_privacy.hide_all").title} value={hidden ?? shortcut}
          control={!barHolds ? <Button size="sm" onClick={() => act(api.privacySetHidden(!hidden))}>{hidden ? t("Show EchoLedger windows") : t("Hide now")}</Button> : undefined} />
        {status && status.displays > 1 && (
          <ListRow compact anchor="share_privacy.displays" title={setting("share_privacy.displays").title} value={displaysValue(status.floatingOpen, moved)}
            disabled={!status.floatingOpen} onClick={() => act(api.privacyMoveToOtherDisplay(), () => setMoved(true))} />
        )}
      </Group>

      <Group title={t("Diagnostics")}>
        <SwitchSetting id="share_privacy.diagnostics" on={settings.sendDiagnostics} onChange={(v) => void patch({ sendDiagnostics: v })} />
        <ListRow compact anchor="share_privacy.copy" title={setting("share_privacy.copy").title} value={copied === "diag" ? t("Copied") : undefined}
          onClick={() => act(api.privacyDiagnostics().then((text) => copy("diag", text)))} />
      </Group>
    </div>
  );
}

/** Without `ca_privacy_v2`: the Live Assist card or the captions as before, hidden unless shown from that window (its
 * own menu), and while it is shown the button that hides it again. */
function LegacyPinnedRow({ which }: { which: PinnedWindow }) {
  const { view, toggle, problem } = useShareToggle(which);
  const anchor = which === "card" ? "share_privacy.card" : "share_privacy.captions";
  return (
    <ListRow compact anchor={anchor} title={setting(anchor).title} meta={problem ?? SHOW_FROM_BADGE[which]} value={pinnedValue(view)}
      control={view?.shown ? <Button size="sm" onClick={toggle}>{t(view.switchLabel)}</Button> : undefined} />
  );
}

/** With `ca_privacy_v2` (CA-A4): one of the four windows, its name, the line (what screen shares and recordings see of it
 * now) and its switch, the same as on the window. The main window outside a call says when it is private by itself. */
/** Learn more: what private does and doesn't change, opened in place. */
function LearnMoreRow() {
  const [open, setOpen] = useState(false);
  const learn = setting("share_privacy.learn");
  return (
    <>
      <ListRow compact anchor="share_privacy.learn" title={learn.title} expanded={open} chevron onClick={() => setOpen((o) => !o)} />
      {open && <li className="el-row el-row--compact el-row--note" data-testid="share-learn-more"><p className="el-secondary">{learn.description}</p></li>}
    </>
  );
}

function WindowShareRow({ which, accountPrivate = true }: { which: PinnedWindow; accountPrivate?: boolean }) {
  const { view, toggle, problem } = useShareToggle(which);
  const anchor = SHARE_ANCHOR[which];
  // The row's own line: its state in colour, and why when the person didn't choose it (Change is the switch above).
  const meta = problem ?? (view ? (
    <>
      <ShareLine view={view} hideChange />
      {which === "main" && accountPrivate && !view.inCall && !view.chosen && <span className="el-caption el-secondary">{t(MAIN_DURING_CALLS)}</span>}
    </>
  ) : undefined);
  return (
    <ListRow compact anchor={anchor} title={setting(anchor).title} meta={meta} metaLines={2}
      control={view ? <ShareToggle view={view} onToggle={toggle} testId={`share-toggle-${which}`} /> : undefined} />
  );
}

/** What is known about a meeting app on this Mac, in the window's language (the core's own line is English). */
function AppState({ row }: { row: MeetingAppRow }) {
  if (row.state === "hidden") return <Badge tone="success">{t("Hidden")}</Badge>;
  if (row.state === "visible") return <Badge tone="warning">{t("Visible")}</Badge>;
  return <>{row.state === "share_tab" ? t("Share a tab") : t("Not checked yet")}</>;
}

/** A meeting app on a Mac: its name, the version that result is kept for, and what is known about it. */
function AppRow({ row }: { row: MeetingAppRow }) {
  return <ListRow compact title={row.name} meta={versionLine(row) ?? undefined} value={<AppState row={row} />} />;
}

/** Screen-share privacy › Check screen-share privacy. */
export function ShareCheckPageV2() {
  const status = usePrivacyStatus();
  const [view, setView] = useState<ShareCheckView | null>(null);
  const [running, setRunning] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [guided, setGuided] = useState<MeetingApp | null>(null);
  const question = useRef<HTMLParagraphElement>(null);
  // The picture goes with the page, and the test card with it.
  useEffect(() => () => setView(null), []);
  useEffect(() => () => void api.shareCheckCard(false).catch(() => undefined), []);
  useEffect(() => {
    if (guided) question.current?.focus();
  }, [guided]);
  const run = async () => {
    setRunning(true);
    setProblem(null);
    try {
      setView(await api.shareCheckRun("asked"));
    } catch (e) {
      setProblem(errorMessage(e));
    } finally {
      setRunning(false);
    }
  };
  const platform = status?.platform ?? "other";
  const line = view ? summary(view, platform, new Date(), status?.apps ?? []) : null;
  const busy = running || !!status?.checkRunning;
  const permissionFirst = platform === "macos" && status && !status.permission && !view
    ? resultLine("error", "permission_missing", status.system, new Date().toISOString(), platform) : null;
  const openSettings = () => void api.openPrivacySettings("screen").catch(() => undefined);
  const startGuided = async (app: MeetingApp) => {
    setProblem(null);
    try {
      await api.shareCheckCard(true);
      setGuided(app);
    } catch (e) {
      setProblem(errorMessage(e));
    }
  };
  const answer = async (visible: boolean) => {
    if (!guided) return;
    await api.shareCheckAnswer(guided, visible).catch((e) => setProblem(errorMessage(e)));
    setGuided(null);
  };
  const cancel = () => {
    setGuided(null);
    void api.shareCheckCard(false).catch(() => undefined);
  };
  return (
    <div className="el-settings-v2" data-testid="share-check">
      <p className="el-secondary">
        {t("EchoLedger opens a small test window and a green control for a moment, captures your screen the way meeting apps do, and shows you the result. The picture stays on this page and is gone when you close it.")}
      </p>
      <div className="el-page__actions el-check-run">
        <Button variant="primary" onClick={() => void run()} disabled={busy}>{busy ? t("Checking…") : view ? t("Check again") : t("Check now")}</Button>
      </div>
      {problem && <p className="el-field__error" role="alert">{problem}</p>}
      {permissionFirst && (
        <p className="el-privacy-line el-privacy-line--warning" data-testid="permission-first">
          <Icons.WarningIcon /><span>{permissionFirst.text}</span><Button size="sm" onClick={openSettings}>{t(OPEN_SYSTEM_SETTINGS)}</Button>
        </p>
      )}
      {view && line && (
        <Card className={`el-check-result el-check-result--${view.result}`}>
          <div className="el-form" data-testid="check-result" role="status">
            <p className={`el-check-line el-check-line--${line.tone}`}>{line.text}</p>
            {line.fix === "open_settings" && <div><Button size="sm" onClick={openSettings}>{t(OPEN_SYSTEM_SETTINGS)}</Button></div>}
            {line.fix === "try_again" && <div><Button size="sm" onClick={() => void run()} disabled={busy}>{t("Try again")}</Button></div>}
            {view.picture && <SidePicturesV2 view={view} />}
          </div>
        </Card>
      )}
      {platform === "macos" && status && (
        <section className="el-group" aria-labelledby="el-phone-test">
          <h2 className="el-caption el-body-strong el-group__title" id="el-phone-test">{t("Test with your phone")}</h2>
          <Card>
            {guided ? (
              <div className="el-form" data-testid="guided">
                <p ref={question} tabIndex={-1} className="el-body-strong">{t("Share your whole screen in :app. A test card is on your screen now. Can you see it on your phone?", { app: status.apps.find((a) => a.app === guided)?.name })}</p>
                <p className="el-secondary">{t(GUIDED_ALONE)}</p>
                <div className="el-page__actions">
                  <Button onClick={() => void answer(true)}>{t("I can see it")}</Button>
                  <Button onClick={() => void answer(false)}>{t("I can't see it")}</Button>
                  <Button variant="quiet" onClick={cancel}>{t("Cancel")}</Button>
                </div>
              </div>
            ) : status.apps.some((a) => a.version) ? (
              <List label={t("Meeting apps to test")} className="el-group__rows">
                {status.apps.filter((a) => a.version).map((a) => (
                  <ListRow key={a.app} compact title={a.name} meta={versionLine(a) ?? undefined} value={<AppState row={a} />}
                    control={<Button size="sm" onClick={() => void startGuided(a.app)} disabled={busy} aria-label={a.needsTest ? t("Test :app", { app: a.name }) : t("Test again for :app", { app: a.name })}>{a.needsTest ? t("Test") : t("Test again")}</Button>} />
                ))}
              </List>
            ) : <p className="el-secondary el-check-none">{t("No meeting apps found on this Mac.")}</p>}
          </Card>
          <p className="el-group__note el-caption el-secondary">{t("Join the same meeting on your phone, share your whole screen on this Mac, then say what your phone shows. The answer is kept for this app version and this macOS version.")}</p>
        </section>
      )}
    </div>
  );
}

/** "What you see" next to "What others see": the same captured screen, the test window drawn where you see it, and as
 * the capture got it, the test area outlined. The patch and outline keep the test window's own pattern (the check's
 * `check-patch` and `check-outline`), so the picture matches what flashed on screen. */
function SidePicturesV2({ view }: { view: ShareCheckView }) {
  const area = (a: [number, number, number, number] | null) => (a ? { insetInlineStart: `${a[0] * 100}%`, insetBlockStart: `${a[1] * 100}%`, inlineSize: `${a[2] * 100}%`, blockSize: `${a[3] * 100}%` } : undefined);
  return (
    <div className="el-check-pictures" dir="ltr">
      <figure>
        <div className="el-check-frame">
          <img src={view.picture!} alt="" />
          <span className="el-check-mark check-patch" style={area(view.testArea)} />
        </div>
        <figcaption className="el-caption el-secondary">{t("What you see")}</figcaption>
      </figure>
      <figure>
        <div className="el-check-frame">
          <img src={view.picture!} alt={t("Your screen as a screen share captured it")} />
          <span className="el-check-mark check-outline" style={area(view.testArea)} />
        </div>
        <figcaption className="el-caption el-secondary">{t("What others see")}</figcaption>
      </figure>
    </div>
  );
}
