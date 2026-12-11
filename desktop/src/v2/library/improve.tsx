// Improve a transcript on the recording page (RTX-01, contract 2.0.0-ab and -ac), as the phone has it: the one line over
// the transcript (lib/improve's improveLine), the sheet that starts one (also ⋯ › Re-transcribe…), and ⋯ › Versions,
// where an earlier version becomes the transcript again. How far it is shows in the line, never in a floating message.
import { useEffect, useRef, useState } from "react";
import { api, errorMessage, type LibraryItem, type TranscriptVersion } from "../../lib/ipc";
import type { ImproveLine, ImproveOffer } from "../../lib/improve";
import { englishOnlyRisk, languageLabel, menuLabel, MAIN_LANGUAGES, MORE_LANGUAGES, normalizeLanguage } from "../../lib/languages";
import { dayMonth } from "../../lib/format";
import { Banner, Button, Dialog, Select, Segmented } from "../components";
import { sayProblem, type Say } from "./organise";
import { lineDir, useT } from "../../i18n";

/** Speakers as the sheet offers them: Auto, 2, or 3 for "3 or more". */
export type ImproveSpeakers = 2 | 3 | null;
type SpeakersChoice = "auto" | "2" | "3";

/**
 * The line over the transcript: a quick transcript offers Improve (the sheet); while one waits or runs, how far it is
 * with Cancel; then "Better transcript ready", or that it failed with Try again. Cancel and Try again work once a press.
 */
export function ImproveBanner({ line, onImprove, onCancel, onTryAgain }: {
  line: ImproveLine;
  onImprove: () => void;
  onCancel: () => Promise<void>;
  onTryAgain: () => Promise<void>;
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
        <Banner testId="improve" action={<Button size="sm" variant="secondary" onClick={onImprove}>{t("Improve")}</Button>}>
          {t("This is a quick transcript. Make a better one?")}
        </Banner>
      );
    case "running":
      return (
        <Banner testId="improve" action={<Button size="sm" variant="quiet" aria-disabled={busy || undefined} onClick={() => once(onCancel)}>{t("Cancel")}</Button>}>
          {t("Improving transcript… :percent%", { percent: line.progress })}
        </Banner>
      );
    case "done":
      return <Banner testId="improve">{t("Better transcript ready")}</Banner>;
    case "failed":
      return (
        <Banner testId="improve" tone="warning"
          action={<Button size="sm" variant="secondary" loading={busy} loadingLabel={t("Starting…")} onClick={() => once(onTryAgain)}>{t("Try again")}</Button>}>
          {t("Couldn't improve the transcript. Your current transcript is safe.")}
        </Banner>
      );
  }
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
        <Button variant="primary" onClick={start}>{warned ? t("Re-transcribe anyway") : t("Improve")}</Button></>}>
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

/** ⋯ › Versions: the transcript, then the earlier versions with how long each is kept; "Use this version" brings one back. */
export function VersionsDialog({ sessionId, onClose, onUsed, say }: { sessionId: string; onClose: () => void; onUsed: () => void; say: Say }) {
  const { t } = useT();
  const [versions, setVersions] = useState<TranscriptVersion[] | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const sayRef = useRef(say);
  sayRef.current = say;
  useEffect(() => {
    let live = true;
    api.transcriptVersions(sessionId).then((r) => live && setVersions(r?.versions ?? []), (e) => {
      if (!live) return;
      setVersions([]);
      sayProblem(sayRef.current, errorMessage(e));
    });
    return () => {
      live = false;
    };
  }, [sessionId]);
  const use = async (id: string) => {
    if (busy) return;
    setBusy(id);
    try {
      await api.useTranscriptVersion(sessionId, id);
      onUsed();
      onClose();
    } catch (e) {
      sayProblem(say, errorMessage(e));
      setBusy(null);
    }
  };
  return (
    <Dialog open title={t("Versions")} onClose={onClose} actions={<Button onClick={onClose}>{t("Close")}</Button>}>
      {versions && (versions.some((v) => !v.current) ? (
        <ul className="el-versions">
          {versions.map((v) => (
            <li key={v.transcript_id} className="el-versions__row">
              <span className="el-versions__text">
                <span className="el-body-strong">{v.language ? languageLabel(v.language) : t("Auto")}</span>
                <span className="el-caption el-secondary">{v.current ? t("Current") : t("Kept until :date", { date: v.kept_until ? dayMonth(new Date(v.kept_until)) : "" })}</span>
              </span>
              {!v.current && (
                <Button size="sm" variant="quiet" loading={busy === v.transcript_id} loadingLabel={t("Starting…")} onClick={() => void use(v.transcript_id)}>{t("Use this version")}</Button>
              )}
            </li>
          ))}
        </ul>
      ) : <p className="el-body el-secondary">{t("There are no earlier versions.")}</p>)}
    </Dialog>
  );
}
