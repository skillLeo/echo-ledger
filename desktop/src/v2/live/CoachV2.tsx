// Coach (the rail's place between Live and Ask): Live Assist, the interview and meeting coach. One wide card for what
// comes next ("Interview or important meeting coming up?": practise an interview, free, or prepare a call), the upcoming
// sessions, and Live Assist on every call recorded by itself (off unless turned on; it uses the plan's Live Assist
// minutes). During a call with no Live Assist on it, it offers "Get help on this call": Live Assist on that recording,
// no prep. In the window's
// language (D-261).
import { newNames, RENAME_NOTICE, RENAME_NOTICE_DAYS } from "../../i18n/names";
import { useEffect, useId, useState } from "react";
import { api, type Settings } from "../../lib/ipc";
import { Button, Card, Icon, Icons, Toggle } from "../components";
import type { Prep } from "../assist/adapter";
import { PrepScreen } from "../assist/PrepScreen";
import { PanelToggle } from "../shell/NavRail";
import { LiveAssistSection } from "./LiveAssistSection";
import { useAssistHelp } from "./offered";

export { liveAssistOffered } from "./offered";
import { t, useLanguage } from "../../i18n";
import { unlessStarting } from "../../lib/assistButton";

/** Where the first sight of the new name is kept (ms), for the rename notice's 30 days. */
export const RENAMED_SEEN_KEY = "echoledger.callAssistantRenamedSeen";

/** Whether the rename notice shows (pure): the new names on, someone who used Live Assist, within 30 days of first seeing it. */
export function renameNoticeShows(named: boolean, usedBefore: boolean, firstSeen: number | null, now: number): boolean {
  return named && usedBefore && (firstSeen === null || now - firstSeen < RENAME_NOTICE_DAYS * 24 * 3600 * 1000);
}

export function useRenameNotice(named: boolean, usedBefore: boolean): boolean {
  const [firstSeen] = useState<number | null>(() => {
    const kept = Number(globalThis.localStorage?.getItem(RENAMED_SEEN_KEY));
    return Number.isFinite(kept) && kept > 0 ? kept : null;
  });
  const shows = renameNoticeShows(named, usedBefore, firstSeen, Date.now());
  useEffect(() => {
    if (shows && firstSeen === null) globalThis.localStorage?.setItem(RENAMED_SEEN_KEY, String(Date.now()));
  }, [shows, firstSeen]);
  return shows;
}

/** Live Assist's name wherever it is offered. */
export const COACH_TITLE = "Live Assist · your interview and meeting coach";

export type CoachV2Props = {
  projects: { id: string; name: string }[];
  /** The call being recorded (its client ref), for "Get help on this call"; null when none is. */
  recordingRef: string | null;
  /** The app's action runner (a notice on failure). */
  run: <T>(fn: () => Promise<T>, ok?: string) => Promise<T | undefined>;
  /** Counts the menus' Practice an Interview… picks: each opens the practice. */
  practiceRequest?: number;
};

export function CoachV2({ projects, recordingRef, run, practiceRequest = 0 }: CoachV2Props) {
  useLanguage();
  const cardId = useId();
  const [prep, setPrep] = useState<Prep | "new" | "practice" | null>(null);
  useEffect(() => {
    if (practiceRequest > 0) setPrep("practice");
  }, [practiceRequest]);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [helping, setHelping] = useState(false);
  // "Get help on this call" while no Live Assist runs on it.
  const helpOffered = useAssistHelp(recordingRef);
  useEffect(() => {
    api.settings().then(setSettings, () => undefined);
  }, []);

  const named = newNames();
  // People who used Live Assist read once, for 30 days from the first time they see the new name, that it was renamed.
  const renamed = useRenameNotice(named, !!settings && (settings.assistHintLevel != null || settings.assistThinking != null || settings.assistEveryCall));
  if (prep) {
    return <PrepScreen prep={typeof prep === "object" ? prep : null} practice={prep === "practice"} projects={projects} backLabel={t("Coach")}
      onBack={() => setPrep(null)} onStarted={() => setPrep(null)} />;
  }

  const helpNow = async () => {
    if (!recordingRef || helping) return;
    setHelping(true);
    try {
      await run(() => unlessStarting(() => api.assistStart(null, null, false, recordingRef)));
    } finally {
      setHelping(false);
    }
  };
  const everyCall = (on: boolean) => {
    // Shown at once; put back when it isn't kept.
    setSettings((s) => (s ? { ...s, assistEveryCall: on } : s));
    void run(async () => {
      setSettings(await api.updateSettings({ assistEveryCall: on }));
      return true;
    }).then((kept) => {
      if (!kept) setSettings((s) => (s ? { ...s, assistEveryCall: !on } : s));
    });
  };

  return (
    <div className="el-page el-page--narrow" data-v2="coach">
      <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{t(COACH_TITLE)}</h1></header>
      {named && <p className="el-secondary el-page__line" dir="auto">{t("Help in interviews and client meetings.")}</p>}
      {named && renamed && <p className="el-secondary el-coach-renamed" role="note" dir="auto" data-testid="assist-renamed">{t(RENAME_NOTICE)}</p>}

      {recordingRef && helpOffered && (
        <Card className="el-coach-now">
          <p className="el-body" dir="auto">{t("A call is being recorded.")}</p>
          <Button size="sm" variant="primary" icon={named ? Icons.HeadsetIcon : Icons.SparkleIcon} loading={helping} loadingLabel={t("Starting…")} onClick={() => void helpNow()}>{t("Get help on this call")}</Button>
        </Card>
      )}

      <section className="el-coach-card" aria-labelledby={cardId}>
        <span className="el-coach-card__icon" aria-hidden="true"><Icon icon={named ? Icons.HeadsetIcon : Icons.SparkleIcon} size="lg" /></span>
        <div className="el-coach-card__text">
          <h2 className="el-title-s" id={cardId} dir="auto">{t("Interview or important meeting coming up?")}</h2>
          <p className="el-secondary" dir="auto">
            {t("Practice with an interviewer who asks real questions, or prepare a call: who it's with, your goals and documents. During the call, hints appear on a private card.")}
          </p>
        </div>
        <div className="el-coach-card__actions">
          <Button variant="primary" onClick={() => setPrep("practice")}>{t("Practice an interview (free)")}</Button>
          <Button onClick={() => setPrep("new")}>{t("Prepare a call")}</Button>
        </div>
      </section>

      <LiveAssistSection coach onPrep={(p) => setPrep(p)} />

      <section className="el-group" aria-label={t("On every call")}>
        <h2 className="el-caption el-body-strong el-group__title">{t("On every call")}</h2>
        <Card className="el-live-tool">
          <Toggle label={t("Help on every call automatically")} checked={!!settings?.assistEveryCall} disabled={!settings}
            hint={t("Starts Live Assist on every call that records by itself, with no prep. Each call uses your plan's Live Assist minutes.")}
            onChange={everyCall} />
        </Card>
      </section>
    </div>
  );
}
