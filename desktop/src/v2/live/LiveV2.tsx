// The Live tab in the new look (ui_v2.live, IA 3), the live tools (UX-10): one line on top for Auto-record calls &
// meetings (On or Off with Change, which opens Calls & meetings; Needs setup with Fix; for a viewer, that recording is
// off for viewers), then Live Assist (upcoming sessions and a new one, only while live_assist is on), Live Translate,
// Dictation and Captions; each opens its feature or its one settings home. No Record of its own: Record is the rail's,
// its menu has the voice note and the Auto-record switch. In the window's language (D-261).
import { PanelToggle } from "../shell/NavRail";
import { useEffect, useId, useState } from "react";
import { api, type AppStatus, type Settings } from "../../lib/ipc";
import { prettyShortcut } from "../../lib/format";
import { Button, Card, Icons, List, ListRow, Status } from "../components";
import type { StatusKind } from "../components/Badge";
import type { Prep } from "../assist/adapter";
import { PrepScreen } from "../assist/PrepScreen";
import { LiveAssistSection } from "./LiveAssistSection";
import { PlanBadge, useLocked } from "../../views/main/Upgrade";
import { LiveTranslateV2 } from "./LiveTranslateV2";
import { UNAVAILABLE_WORDS, translateAvailability, useTranslateAvailability } from "../../lib/translate";
import { t, useLanguage } from "../../i18n";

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
};

/**
 * Auto-record's one line on Live (UX-10), with the status dot the panel's foot uses: Off, with Change (Calls & meetings),
 * whenever it is off; on, Needs setup with Fix while the Ready check found a problem (the foot's words), else On with
 * Change. A viewer can't record: recording is off for viewers, with nothing to press. In the window's language.
 */
export function autoRecordLine(status: Pick<AppStatus, "autoMode" | "callsReady">, canRecord = true): { text: string; action: "fix" | "change" | null; kind: StatusKind } {
  if (!canRecord) return { text: t("Recording is off for viewers"), action: null, kind: "idle" };
  if (!status.autoMode) return { text: t("Auto-record calls & meetings: Off"), action: "change", kind: "idle" };
  if (status.callsReady === false) return { text: t("Auto-record calls & meetings: Needs setup"), action: "fix", kind: "setup" };
  return { text: t("Auto-record calls & meetings: On"), action: "change", kind: "ready" };
}

export function LiveV2({ status, assistOn, projects, onCaptions, onSettings, onSetup, canRecord = true, run }: LiveV2Props) {
  useLanguage();
  const lineId = useId();
  const [prep, setPrep] = useState<Prep | "new" | null>(null);
  const [translateOpen, setTranslateOpen] = useState(false);
  const [settings, setSettings] = useState<Settings | null>(null);
  // As today's Record page: a plan without Live Translate shows it locked, with the plan that has it; a server without
  // it doesn't show it.
  const translateLocked = useLocked("live_translate");
  const translateAnswer = useTranslateAvailability();
  const translate = translateAvailability(translateAnswer, status.platform, status.plan.liveTranslate && !translateLocked);
  // Listed where it runs, and where it is held back by the system or the plan (saying which); a server without it at all
  // doesn't list it.
  const translateShown = translate.available || translate.reason === "platform" || translateLocked || (translateAnswer?.reason === "plan");

  useEffect(() => {
    api.settings().then(setSettings, () => undefined);
  }, []);

  if (prep) {
    return <PrepScreen prep={prep === "new" ? null : prep} projects={projects} onBack={() => setPrep(null)} onStarted={() => setPrep(null)} />;
  }

  const auto = autoRecordLine(status, canRecord);
  const key = (action: "dictation" | "toggle_captions") => {
    const k = settings?.shortcuts?.[action];
    return k ? prettyShortcut(k, status.platform) : null;
  };

  return (
    <div className="el-page el-page--narrow" data-v2="live">
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{t("Live")}</h1></header>

      {/* Auto-record's one line (UX-10): the switch is Record's menu's; Change opens Calls & meetings, with the rules. The
          line describes its button, so "Change" and "Fix" say what they change. */}
      <p className={`el-live-auto el-secondary${auto.kind === "setup" ? " el-live-auto--problem" : ""}`} data-testid="live-auto-record">
        <Status kind={auto.kind}><span id={lineId} dir="auto">{auto.text}</span></Status>
        {auto.action && <span aria-hidden="true">{" · "}</span>}
        {auto.action === "fix"
          ? <button type="button" className="el-live-auto__action" aria-describedby={lineId} onClick={() => (onSetup ? onSetup() : onSettings("calls"))}>{t("Fix")}</button>
          : auto.action === "change" ? <button type="button" className="el-live-auto__action" aria-describedby={lineId} onClick={() => onSettings("calls")}>{t("Change")}</button> : null}
      </p>

      {assistOn && <LiveAssistSection onPrep={setPrep} />}

      <section className="el-group" aria-label={t("During a call")}>
        <h2 className="el-caption el-body-strong el-group__title">{t("During a call")}</h2>
        <Card>
          <List label={t("During a call")} className="el-group__rows">
            {translateShown && (
              <ListRow compact icon={Icons.LanguagesIcon} iconStyle="plain" title={t("Live Translate")}
                meta={translate.reason ? t(UNAVAILABLE_WORDS[translate.reason]) : t("Translate what a game or video says, as it is said")}
                badge={translate.reason === "plan" ? <PlanBadge feature="live_translate" /> : undefined} chevron onClick={() => setTranslateOpen(!translateOpen)} />
            )}
            <ListRow compact icon={Icons.KeyboardIcon} iconStyle="plain" title={t("Dictation")} meta={t("Speak, and the words are typed where you are")}
              value={key("dictation") ?? undefined} chevron onClick={() => onSettings("voice")} />
            <ListRow compact icon={Icons.CaptionsIcon} iconStyle="plain" title={t("Captions")}
              meta={status.recording ? (status.captionsLive ? t("On for this recording") : t("Off for this recording")) : t("Live text while you record")}
              value={key("toggle_captions") ?? undefined}
              control={status.recording ? <Button size="sm" onClick={onCaptions}>{status.captionsLive ? t("Turn off") : t("Turn on")}</Button> : undefined}
              chevron={!status.recording} onClick={status.recording ? undefined : () => onSettings("captions")} />
          </List>
        </Card>
        {translateOpen && translateShown && <LiveTranslateV2 run={run} unavailable={translate.reason} planBadge={<PlanBadge feature="live_translate" />} />}
      </section>
    </div>
  );
}
