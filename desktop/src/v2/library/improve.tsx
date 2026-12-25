// Improve a transcript on the recording page (RTX-01, contract 2.0.0-ab and -ac), as the phone has it: the one line over
// the transcript (lib/improve's improveLine), the sheet that starts one (also ⋯ › Re-transcribe…), and ⋯ › Versions,
// where an earlier version becomes the transcript again. How far it is shows in the line, never in a floating message.
import { useEffect, useRef, useState } from "react";
import { api, type LibraryItem, type TranscriptVersion } from "../../lib/ipc";
import { improveRefusal, type ImproveLine, type ImproveOffer } from "../../lib/improve";
import { canTryAgain, englishOnlyRisk, failureLine, languageLabel, menuLabel, MAIN_LANGUAGES, MORE_LANGUAGES, needsKeyAction, normalizeLanguage } from "../../lib/languages";
import { openSettingsSection } from "../../lib/entitlements";
import { dayMonth } from "../../lib/format";
import { Banner, Button, Dialog, Icons, Select, Segmented } from "../components";
import { lineDir, useT } from "../../i18n";

/** How long the announcer keeps what it said, so a screen reader reads it once and a later visit does not find it. */
export const ANNOUNCE_CLEAR_MS = 5_000;

/** Why a start was refused, in the app's words ([code] from improveRefusal; the phone's improveFailedWords). */
function refusalWords(t: (key: string) => string, code: string): string {
  switch (code) {
    case "busy":
      return t("Another change to this recording is still being made. Try again in a moment.");
    case "cannot_retranscribe":
      return t("This recording can't be improved yet.");
    case "rate_limited":
      return t("Too many tries. Wait a minute, then try again.");
    case "improved_often":
      return t("You can improve a recording 3 times a day. Try again tomorrow.");
    case "offline":
      return t("Check the connection and try again.");
    default:
      return t("Try again in a moment.");
  }
}

/** Speakers as the sheet offers them: Auto, 2, or 3 for "3 or more". */
export type ImproveSpeakers = 2 | 3 | null;
type SpeakersChoice = "auto" | "2" | "3";

/**
 * The line over the transcript: a quick transcript offers Improve (the sheet); while one waits or runs, how far it is,
 * with Cancel unless the run is the recording's only transcript (a Cancel that fails says why under it); then "Better
 * transcript ready", or that it failed and why in the app's own words, with Try again where trying again can help (or
 * Add my Groq key where a key is missing or refused). Cancel and Try again work once a press. Not a live region: the
 * page's ImproveAnnouncer says the start and the end, never each percent.
 */
export function ImproveBanner({ line, onImprove, onCancel, onTryAgain, cancelProblem }: {
  line: ImproveLine;
  onImprove: () => void;
  onCancel: () => Promise<void>;
  onTryAgain: () => Promise<void>;
  /** Why the last Cancel did not stop it (improveRefusal's code); null when it did or none was asked. */
  cancelProblem?: string | null;
}) {
  const { t } = useT();
  const [busy, setBusy] = useState(false);
  const once = (action: () => Promise<void>) => {
    if (busy) return;
    setBusy(true);
    void action().finally(() => setBusy(false));
  };
  switch (line.kind) {
    case "quick":
      return (
        <Banner testId="improve" live={false} action={<Button size="sm" variant="secondary" onClick={onImprove}>{t("Improve")}</Button>}>
          {t("This is a quick transcript. Make a better one?")}
        </Banner>
      );
    case "running":
      return (
        <Banner testId="improve" live={false} action={line.cancellable
          ? <Button size="sm" variant="quiet" loading={busy} loadingLabel={t("Cancelling…")} onClick={() => once(onCancel)}>{t("Cancel")}</Button> : undefined}>
          <span>{t("Improving transcript… :percent%", { percent: line.progress })}</span>
          {cancelProblem && <span className="el-caption">{`${t("Couldn't stop it.")} ${cancelProblem === "offline" ? t("Check the connection and try again.") : t("Try again in a moment.")}`}</span>}
        </Banner>
      );
    case "done":
      return <Banner testId="improve" live={false}>{t("Better transcript ready")}</Banner>;
    case "failed": {
      const why = line.refusal ? refusalWords(t, line.refusal) : line.code ? failureLine(line.code) : null;
      const action = needsKeyAction(line.code)
        ? <Button size="sm" variant="secondary" icon={Icons.SettingsIcon} onClick={() => openSettingsSection("transcription-key")}>
          {line.code === "own_key_rejected" ? t("Check my Groq key") : t("Add my Groq key")}</Button>
        : canTryAgain(line.refusal ?? line.code)
          ? <Button size="sm" variant="secondary" loading={busy} loadingLabel={t("Starting…")} onClick={() => once(onTryAgain)}>{t("Try again")}</Button>
          : undefined;
      return (
        <Banner testId="improve" tone="warning" live={false} action={action}>
          <span>{t("Couldn't improve the transcript. Your current transcript is safe.")}</span>
          {why && <span className="el-caption" dir={lineDir(why)}>{why}</span>}
        </Banner>
      );
    }
  }
}

/**
 * What a screen reader hears of the Improve (RTX-01, the phone's ImproveAnnouncer): "Improving transcript…" once as it
 * starts, then that it is ready, that it failed or, after this page's own Cancel worked ([stopped]), that it stopped;
 * and "Couldn't stop it." when a Cancel did not ([cancelFailed]). Never each percent, a re-draw, or the same words again
 * when the line comes back. Not what the page found as it opened (a run under way, or one that ended a moment ago),
 * unless the page started or stopped it ([acted]). One polite live region that draws nothing, emptied a few seconds
 * after it spoke so it is read once.
 */
export function ImproveAnnouncer({ line, stopped, acted, cancelFailed = false }: { line: ImproveLine | null; stopped: boolean; acted: boolean; cancelFailed?: boolean }) {
  const { t } = useT();
  const words = line?.kind === "running" ? t("Improving transcript…")
    : line?.kind === "done" ? t("Better transcript ready")
      : line?.kind === "failed" ? t("Couldn't improve the transcript. Your current transcript is safe.")
        : stopped ? t("Stopped. Your transcript is unchanged.") : "";
  const heard = useRef(words);
  // Something about the Improve was on the page as it opened: from then on each change is news.
  const seen = useRef(words !== "");
  const [spoken, setSpoken] = useState("");
  useEffect(() => {
    if (!words || words === heard.current) return;
    heard.current = words;
    if (seen.current || acted) setSpoken(words);
    seen.current = true;
  }, [words, acted]);
  useEffect(() => {
    if (cancelFailed) setSpoken(t("Couldn't stop it."));
  }, [cancelFailed, t]);
  useEffect(() => {
    if (!spoken) return;
    const clear = setTimeout(() => setSpoken(""), ANNOUNCE_CLEAR_MS);
    return () => clearTimeout(clear);
  }, [spoken]);
  return <div className="el-visually-hidden" role="status" aria-live="polite" aria-atomic="true" data-testid="improve-announcer">{spoken}</div>;
}

/**
 * Improve transcript (also ⋯ › Re-transcribe…): Language, Auto (recommended) or one picked, starting at the recording's
 * own, never English by itself, with the warning once before English only would translate the Urdu; Speakers, Auto · 2
 * · 3 or more, only where the server says they are used; and the plan minutes it would use, as the server estimates them
 * (no line when it bills nothing, or before the server said). [onImprove] gets "auto" or the language's code.
 */
export function ImproveDialog({ item, offer, onClose, onImprove }: {
  item: LibraryItem;
  /** The server's (2.0.0-ac); null before it answered. */
  offer: ImproveOffer | null;
  onClose: () => void;
  onImprove: (language: string, speakers: ImproveSpeakers) => void;
}) {
  const { t, tc } = useT();
  const [language, setLanguage] = useState<string>(normalizeLanguage(item.language) ?? "auto");
  const [speakers, setSpeakers] = useState<SpeakersChoice>("auto");
  const [warned, setWarned] = useState(false);
  const risk = language === "en" && englishOnlyRisk(item.transcript?.final_language, item.transcript?.preview);
  const options = [
    { value: "auto", label: t("Auto (recommended)") },
    ...[...MAIN_LANGUAGES, ...MORE_LANGUAGES].filter((o) => o.value).map((o) => ({ value: o.value as string, label: menuLabel(o) })),
  ];
  const speakersShown = offer?.speakersSupported ?? true;
  const minutes = offer?.estimateMinutes ?? null;
  const uses = minutes === null ? null : tc("Uses about :count min of your plan.", minutes);
  const warning = t("English only would translate the Urdu in this recording into English. Choose Urdu (with English words) to keep what was said.");
  const start = () => {
    if (risk && !warned) {
      setWarned(true);
      return;
    }
    onImprove(language, !speakersShown || speakers === "auto" ? null : (Number(speakers) as 2 | 3));
    onClose();
  };
  return (
    <Dialog open title={t("Improve transcript")} onClose={onClose}
      actions={<><Button onClick={onClose}>{t("Cancel")}</Button>
        <Button variant="primary" onClick={start}>{warned ? t("Improve anyway") : t("Improve")}</Button></>}>
      {/* Separate fields, spaced as the other sheets' (Import, Request files): Language with its hint, Speakers, the minutes. */}
      <div className="el-form el-form--flush">
        <div className="el-field">
          <Select label={t("Language")} options={options} value={language} onChange={(v) => { setLanguage(v); setWarned(false); }} />
          {language === "auto" && <p className="el-caption el-secondary">{t("Urdu, English, Roman Urdu, Arabic or mixed")}</p>}
          {warned && <p className="el-caption el-row__error" role="alert" dir={lineDir(warning)}>{warning}</p>}
        </div>
        {speakersShown && (
          <div className="el-field">
            {/* Seen as Language's is; the choices' group carries the same name for a screen reader. */}
            <span className="el-field__label" aria-hidden="true">{t("Speakers")}</span>
            <Segmented label={t("Speakers")} value={speakers} onChange={setSpeakers}
              options={[{ value: "auto", label: t("Auto") }, { value: "2", label: "2" }, { value: "3", label: t("3 or more") }]} />
          </div>
        )}
        {uses && <p className="el-caption el-secondary" dir={lineDir(uses)}>{uses}</p>}
      </div>
    </Dialog>
  );
}

/**
 * ⋯ › Versions: the transcript, then the earlier versions (kept 30 days after an Improve replaced them), each with its
 * language, the day it was made and Current or how long it is kept; "Use this version" makes one the transcript again.
 * While the list loads, when it cannot (with Try again), and when a switch fails, the dialog says so; a failed switch
 * reads the list again, so a version no longer kept (404) goes away. The phone's VersionsSheet.
 */
export function VersionsDialog({ sessionId, onClose, onUsed }: { sessionId: string; onClose: () => void; onUsed: () => void }) {
  const { t } = useT();
  const [versions, setVersions] = useState<TranscriptVersion[] | null | "error">(null);
  const [attempt, setAttempt] = useState(0);
  const [busy, setBusy] = useState<string | null>(null);
  const [useProblem, setUseProblem] = useState<string | null>(null);
  const problem = useRef<HTMLParagraphElement>(null);
  // Read again after a failed switch: the list stays while it is read (and if that read fails), so focus never drops.
  const keepList = useRef(false);
  useEffect(() => {
    let live = true;
    const keep = keepList.current && Array.isArray(versions);
    keepList.current = false;
    if (!keep) setVersions(null);
    api.transcriptVersions(sessionId).then((r) => live && setVersions(r?.versions ?? []), () => live && !keep && setVersions("error"));
    return () => {
      live = false;
    };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sessionId, attempt]);
  // A failed switch: focus on why, which stays where the pressed button may go.
  useEffect(() => {
    if (useProblem) problem.current?.focus();
  }, [useProblem]);
  const use = async (id: string) => {
    if (busy) return;
    setBusy(id);
    setUseProblem(null);
    try {
      await api.useTranscriptVersion(sessionId, id);
      onUsed();
      onClose();
    } catch (e) {
      const code = improveRefusal(e);
      const why = code === "busy" ? t("Another change to this recording is still being made. Try again in a moment.")
        : code === "gone" ? t("That version is no longer kept.")
          : code === "offline" ? t("Check the connection and try again.") : t("Try again in a moment.");
      setUseProblem(`${t("Couldn't switch to this version.")} ${why}`);
      // The list as the server has it now (a version no longer kept goes away), the old one shown meanwhile.
      keepList.current = true;
      setAttempt((n) => n + 1);
    } finally {
      setBusy(null);
    }
  };
  const day = (iso: string | null | undefined) => (iso && !Number.isNaN(Date.parse(iso)) ? dayMonth(new Date(iso)) : null);
  return (
    <Dialog open title={t("Versions")} onClose={onClose} actions={<Button onClick={onClose}>{t("Close")}</Button>}>
      {useProblem && <p ref={problem} tabIndex={-1} className="el-caption el-row__error" role="alert" dir={lineDir(useProblem)}>{useProblem}</p>}
      {versions === null ? <p className="el-body el-secondary" role="status">{t("Loading versions…")}</p>
        : versions === "error" ? (
          <div className="el-versions__error" role="alert">
            <p className="el-body">{t("Couldn't load the versions.")}</p>
            <Button size="sm" variant="secondary" onClick={() => setAttempt((n) => n + 1)}>{t("Try again")}</Button>
          </div>
        ) : versions.some((v) => !v.current) ? (
          <ul className="el-versions">
            {versions.map((v) => {
              const kept = !v.current ? day(v.kept_until) : null;
              const about = [day(v.completed_at), v.current ? t("Current") : kept ? t("Kept until :date", { date: kept }) : null].filter(Boolean).join(" · ");
              return (
                <li key={v.transcript_id} className="el-versions__row">
                  <span className="el-versions__text">
                    <span className="el-body-strong">{v.language ? languageLabel(v.language) : t("Auto")}</span>
                    {about && <span className="el-caption el-secondary">{about}</span>}
                  </span>
                  {!v.current && (
                    <Button size="sm" variant="quiet" loading={busy === v.transcript_id} loadingLabel={t("Switching…")} onClick={() => void use(v.transcript_id)}>{t("Use this version")}</Button>
                  )}
                </li>
              );
            })}
          </ul>
        ) : <p className="el-body el-secondary">{t("There are no earlier versions.")}</p>}
    </Dialog>
  );
}
