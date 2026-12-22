// The Live tab in the new look (ui_v2.live, IA 3), the live tools (UX-10): one line on top for Auto-record calls &
// meetings (On or Off with Change, which opens Calls & meetings; Needs setup with Fix; for a viewer, that recording is
// off for viewers), then the overview: one card of rows (Live Assist without the new names, Live Translate, Dictation,
// Captions), each with a plain icon, what it does in one line, its state when it has one and its one Start. Each tool is a page of its own (Live's panel chooses
// it): Live Translate's form is only on its page. Each button says what it does: Dictation's opens how to dictate, and
// Captions' turns them on only while a recording runs (else its settings). During a call with no Live Assist on it,
// Live Assist's is "Get help on this call", Live Assist on that recording with no prep; with Live Assist on it, "Show
// Live Assist card"; else "Prepare a call", as in Coach, which holds the rest of Live Assist. No Record of its own: Record is the rail's,
// its menu has the voice note and the Auto-record switch. In the window's language (D-261).
import { newNames } from "../../i18n/names";
import { PanelToggle } from "../shell/NavRail";
import { useEffect, useId, useState, type ReactNode } from "react";
import { api, type AppStatus, type Settings } from "../../lib/ipc";
import { prettyShortcut } from "../../lib/format";
import { Button, Card, Icon, Icons, Status, Toggle } from "../components";
import type { IconType } from "../components/Button";
import type { StatusKind } from "../components/Badge";
import { PrepScreen } from "../assist/PrepScreen";
import { PlanBadge } from "../../views/main/Upgrade";
import { LiveTranslateV2 } from "./LiveTranslateV2";
import { UNAVAILABLE_WORDS } from "../../lib/translate";
import { useAssistHelp, useLiveTranslate } from "./offered";
import { lineDir, t, useLanguage } from "../../i18n";
import { unlessStarting } from "../../lib/assistButton";

/** Live's pages: the overview and each tool's own. */
export type LivePart = "overview" | "translate" | "dictation" | "captions";

/** The Call Assistant's icon: the headset with its new names, never a sparkle (V23-02). */
const assistIcon = () => (newNames() ? Icons.HeadsetIcon : Icons.SparkleIcon);

export type LiveV2Props = {
  status: AppStatus;
  /** Live Assist is on for this person (live_assist). */
  assistOn: boolean;
  projects: { id: string; name: string }[];
  onCaptions: () => void;
  /** A Settings page ("voice", "captions", "calls"). */
  onSettings: (section: string) => void;
  /** Setup & health, for Auto-record's Fix while calls are not set up. */
  onSetup?: () => void;
  /** This person may record (not a viewer): Auto-record's line has its Change and Fix. */
  canRecord?: boolean;
  /** The app's action runner (a notice on failure), for Live Translate's commands. */
  run: <T>(fn: () => Promise<T>, ok?: string) => Promise<T | undefined>;
  /** The page shown (Live's panel chooses it); the overview when left out. */
  part?: LivePart;
  /** A card's Start or a page's back: the page to show. Without it, Live keeps its own. */
  onPart?: (part: LivePart) => void;
};

/**
 * Auto-record's one line on Live (UX-10), with the status dot the panel's foot uses: Off, with Change (Calls & meetings),
 * whenever it is off; on, Needs setup with Fix while the Ready check found a problem (the foot's words), else On with
 * Change. A viewer can't record: recording is off for viewers, with nothing to press. In the window's language.
 */
export function autoRecordLine(status: Pick<AppStatus, "autoMode" | "callsReady">, canRecord = true): { text: string; action: "fix" | "change" | null; kind: StatusKind } {
  if (!canRecord) return { text: t("Recording is off for viewers"), action: null, kind: "idle" };
  if (!status.autoMode) return { text: t("Auto-record calls and meetings: Off"), action: "change", kind: "idle" };
  if (status.callsReady === false) return { text: t("Auto-record calls and meetings: Needs setup"), action: "fix", kind: "setup" };
  return { text: t("Auto-record calls and meetings: On"), action: "change", kind: "ready" };
}

/**
 * One of the overview's rows: its plain icon, name, what it does in one line, a state only when there is one (On for
 * this recording; a requirement this computer doesn't meet), and its Start at the row's end.
 */
function LiveCard({ icon, title, purpose, state, action, onAction, busy, badge, primary }: {
  icon: IconType; title: string; purpose: string; state?: { kind: StatusKind; text: string } | null; action: string; onAction: () => void;
  busy?: boolean; badge?: ReactNode; primary?: boolean;
}) {
  const id = useId();
  // The Start says which tool it is and what it does: "Start translating", described by its line and its state.
  return (
    <li className="el-live-card" aria-labelledby={id}>
      <span className="el-live-card__icon" aria-hidden="true"><Icon icon={icon} size="md" /></span>
      <span className="el-live-card__text">
        <h2 className="el-body-strong el-live-card__title" id={id} dir="auto">{title}{badge}</h2>
        <span className="el-secondary el-live-card__purpose" id={`${id}-purpose`} dir={lineDir(purpose)}>{purpose}</span>
        {/* In Urdu right to left even when a name comes first ("macOS 14.2 …"). */}
        {state && <span className="el-caption el-live-card__state" id={`${id}-state`} dir={lineDir(state.text)}><Status kind={state.kind}>{state.text}</Status></span>}
      </span>
      <Button size="sm" variant={primary ? "primary" : "secondary"} className="el-live-card__start" loading={busy} loadingLabel={t("Starting…")}
        aria-describedby={[`${id}-purpose`, state ? `${id}-state` : null].filter(Boolean).join(" ")} onClick={onAction}>{action}</Button>
    </li>
  );
}

/** A tool's own page: the way back to Live, its name, and what it holds. */
function LivePage({ title, onBack, children, kind }: { title: string; onBack: () => void; children: ReactNode; kind: LivePart }) {
  return (
    <div className="el-page el-page--narrow" data-v2="live" data-live-part={kind}>
      <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack}>{newNames() ? t("Tools") : t("Live")}</Button>
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{title}</h1></header>
      {children}
    </div>
  );
}

export function LiveV2({ status, assistOn, projects, onCaptions, onSettings, onSetup, canRecord = true, run, part, onPart }: LiveV2Props) {
  useLanguage();
  const lineId = useId();
  const [prep, setPrep] = useState(false);
  const [ownPart, setOwnPart] = useState<LivePart>("overview");
  const shown = part ?? ownPart;
  const go = (next: LivePart) => (onPart ? onPart(next) : setOwnPart(next));
  const [settings, setSettings] = useState<Settings | null>(null);
  const [helping, setHelping] = useState(false);
  const { translate, shown: translateShown } = useLiveTranslate(status);
  const call = status.recording?.mode === "call" ? status.recording : null;
  // "Get help on this call" while no Live Assist runs on it.
  const helpOffered = useAssistHelp(call?.clientRef ?? null);

  useEffect(() => {
    api.settings().then(setSettings, () => undefined);
  }, []);

  if (prep) {
    return <PrepScreen projects={projects} onBack={() => setPrep(false)} onStarted={() => setPrep(false)} />;
  }

  const key = (action: "dictation" | "toggle_captions") => {
    const k = settings?.shortcuts?.[action];
    return k ? prettyShortcut(k, status.platform) : null;
  };
  // Live Assist on the call being recorded, with no prep (the phone's Start now).
  const helpNow = async () => {
    if (!call || helping) return;
    setHelping(true);
    try {
      await run(() => unlessStarting(() => api.assistStart(null, null, false, call.clientRef)));
    } finally {
      setHelping(false);
    }
  };
  const captionsAction = status.captionsLive ? t("Turn off captions") : t("Turn on captions");
  const captionsLine = status.recording ? (status.captionsLive ? t("On for this recording") : t("Off for this recording")) : t("Live text while you record");
  // On the overview the line says what Captions do; whether they are on for this recording is its state.
  const captionsState = status.recording ? { kind: (status.captionsLive ? "ready" : "idle") as StatusKind, text: captionsLine } : null;
  const saveSetting = (patch: Partial<Settings>) => void run(async () => setSettings(await api.updateSettings(patch)));

  if (shown === "translate" && translateShown) {
    return (
      <LivePage title={t("Live Translate")} onBack={() => go("overview")} kind="translate">
        <LiveTranslateV2 run={run} unavailable={translate.reason} planBadge={<PlanBadge feature="live_translate" />} />
      </LivePage>
    );
  }
  if (shown === "dictation") {
    const keys = key("dictation");
    const how = !keys ? t("Set a shortcut for Dictation in its settings to start it in any app.")
      : settings?.dictationMode === "push_to_talk" ? t("Hold :keys in any app and speak; let go to stop.", { keys })
        : t("Press :keys in any app to start, and again to stop.", { keys });
    return (
      <LivePage title={t("Dictation")} onBack={() => go("overview")} kind="dictation">
        <Card className="el-live-tool">
          <p className="el-body" dir="auto">{t("Speak, and the words are typed where you are")}</p>
          <p className="el-live-tool__how el-body-strong" data-testid="live-dictation-how" dir="auto">{how}</p>
          <div className="el-live-tool__actions">
            <Button size="sm" onClick={() => onSettings("voice")}>{t("Dictation settings")}</Button>
          </div>
        </Card>
      </LivePage>
    );
  }
  if (shown === "captions") {
    const keys = key("toggle_captions");
    return (
      <LivePage title={t("Captions")} onBack={() => go("overview")} kind="captions">
        <Card className="el-live-tool">
          <p className="el-body" dir="auto">{captionsLine}</p>
          {keys && <p className="el-secondary" dir="auto">{t("Shortcut: :keys", { keys })}</p>}
          {status.recording && (
            <div className="el-live-tool__actions">
              <Button size="sm" variant="primary" onClick={onCaptions}>{captionsAction}</Button>
            </div>
          )}
        </Card>
        <Card className="el-live-tool">
          <Toggle label={t("Captions on every recording")} checked={!!settings?.captionsOnRecord} disabled={!settings}
            hint={t("Captions open by themselves each time a recording starts.")}
            onChange={(on) => saveSetting({ captionsOnRecord: on })} />
          <div className="el-live-tool__actions">
            <Button size="sm" variant="quiet" onClick={() => onSettings("captions")}>{t("Captions settings")}</Button>
          </div>
        </Card>
      </LivePage>
    );
  }

  const auto = autoRecordLine(status, canRecord);
  return (
    <div className="el-page el-page--narrow" data-v2="live" data-live-part="overview">
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{newNames() ? t("Tools") : t("Live")}</h1></header>

      {/* Auto-record's one line (UX-10): the switch is Record's menu's; Change opens Calls & meetings, with the rules. The
          line describes its button, so "Change" and "Fix" say what they change. */}
      <p className={`el-live-auto el-secondary${auto.kind === "setup" ? " el-live-auto--problem" : ""}`} data-testid="live-auto-record">
        <Status kind={auto.kind}><span id={lineId} dir="auto">{auto.text}</span></Status>
        {auto.action && <span aria-hidden="true">{" · "}</span>}
        {auto.action === "fix"
          ? <button type="button" className="el-live-auto__action" aria-describedby={lineId} onClick={() => (onSetup ? onSetup() : onSettings("calls"))}>{t("Fix")}</button>
          : auto.action === "change" ? <button type="button" className="el-live-auto__action" aria-describedby={lineId} onClick={() => onSettings("calls")}>{t("Change")}</button> : null}
      </p>

      <ul className="el-live-cards" aria-label={t("Live tools")}>
        {/* With the new names (ca_names) Tools is Live Translate, Dictation and Captions: the assistant has its own place. */}
        {assistOn && !newNames() && (call ? (
          helpOffered ? (
            <LiveCard icon={assistIcon()} title={t("Live Assist")} primary busy={helping}
              purpose={t("Hints on what to say, on the call you're on")} action={t("Get help on this call")} onAction={() => void helpNow()} />
          ) : (
            <LiveCard icon={assistIcon()} title={t("Live Assist")} purpose={t("Live Assist is on for this call")}
              action={t("Show Live Assist card")} onAction={() => void run(api.assistCardShow)} />
          )
        ) : (
          <LiveCard icon={assistIcon()} title={t("Live Assist")} purpose={t("Hints on what to say, for a call you prepare")}
            action={t("Prepare a call")} onAction={() => setPrep(true)} />
        ))}
        {/* What it does, always; what it needs (a newer Mac, another plan) is its state, never its line. */}
        {translateShown && (
          <LiveCard icon={Icons.LanguagesIcon} title={t("Live Translate")} purpose={t("Translate what a game or video says, as it is said")}
            state={translate.reason === "platform" ? { kind: "idle", text: t("Needs macOS 14.2 or later") }
              : translate.reason === "plan" ? { kind: "idle", text: t(UNAVAILABLE_WORDS.plan) } : null}
            badge={translate.reason === "plan" ? <PlanBadge feature="live_translate" /> : undefined}
            action={t("Start translating")} onAction={() => go("translate")} />
        )}
        <LiveCard icon={Icons.KeyboardIcon} title={t("Dictation")} purpose={t("Speak, and the words are typed where you are")}
          action={t("How to dictate")} onAction={() => go("dictation")} />
        {/* Turn on (or off) only while a recording runs: it does that, in place. Otherwise its settings page. */}
        <LiveCard icon={Icons.CaptionsIcon} title={t("Captions")} purpose={t("Live text while you record")} state={captionsState}
          action={status.recording ? captionsAction : t("Captions settings")} onAction={status.recording ? onCaptions : () => go("captions")} />
      </ul>
    </div>
  );
}
