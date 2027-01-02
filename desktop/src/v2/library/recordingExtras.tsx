// Parts of the v2 recording page that classic's recording view has (docs/v2/audit/parity.csv DT-REC-033, DT-REC-034,
// DT-REC-037, DT-REC-049, DT-REC-104, DT-REC-105): the three steps while a recording is on its way with "Notify me when
// ready", the "Filed by" line, and the offers after an edit (always write
// a word this way for the project, add new words to the vocabulary). Same commands as classic. In the account's language.
import { useEffect, useState } from "react";
import { api, errorMessage, type FilingRule, type LearnOffer, type LibraryItem, type TranscriptProgress } from "../../lib/ipc";
import { stepOf, stepStates, stoppedLine, transcribingLine, type Step } from "../../lib/progress";
import { openFreeUp } from "../../lib/storage";
import { useSessionUpload, type UploadNow } from "../../lib/uploadsNow";
import { itemState } from "../../lib/library";
import { peopleNames } from "../../lib/placeNames";
import { filedByRuleText } from "../../lib/sharing";
import { Button, EmptyState, Icon, Icons, Ring } from "../components";
import { sayProblem, type Say } from "./organise";
import { useReadyIn } from "./readyIn";
import { lineDir, useT, wordsIn, withParts, type Lang } from "../../i18n";

/** The steps' words: what each is called before, while and after it runs. */
function stepWords(step: Step, state: "waiting" | "active" | "done", t: (text: string) => string): string {
  switch (step) {
    case "upload":
      return state === "waiting" ? t("Upload") : state === "active" ? t("Uploading") : t("Uploaded");
    case "transcribe":
      return state === "waiting" ? t("Transcribe") : state === "active" ? t("Transcribing") : t("Transcribed");
    default:
      return state === "waiting" ? t("Improve") : state === "active" ? t("Improving") : t("Improved");
  }
}
const STEPS: Step[] = ["upload", "transcribe", "improve"];
/** What the page says once "Notify me when ready" is asked. */
export function notifyAsked(lang?: Lang): string {
  return wordsIn(lang).t("You'll get a notification when it's ready.");
}
/** The same, in English (as the tests read it). */
export const NOTIFY_ASKED = notifyAsked("en");

/**
 * Upload · Transcribe · Improve while a recording is on its way (nothing once it is ready), the one running marked for
 * screen readers too, and "Notify me when ready" while it uploads or is transcribed. The signs are the list's: a circle
 * not begun, the ring of the running one as far as the app knows, a tick. The running one says all there is to say of it
 * ("Uploading… 42% · about 2 min left"), and no other part of the page says it again.
 */
export function RecordingStepsV2({ item, improving, making, percent = null, progress, say }: {
  item: Pick<LibraryItem, "id" | "status" | "transcript" | "facets">;
  /** The views are being written (the converting line says it in words). */
  improving: boolean;
  /** Which one, for a screen reader at the ring ("Converting to Roman Urdu…"), and how far it is in percent, once its first lines are written. */
  making?: string;
  percent?: number | null;
  /** The newest word of its transcription: the parts done. */
  progress?: TranscriptProgress | null;
  say: Say;
}) {
  const { t } = useT();
  const [asked, setAsked] = useState(false);
  const [asking, setAsking] = useState(false);
  useEffect(() => setAsked(false), [item.id]);
  // An upload from this computer says how far it is; one from another device that it is on its way.
  const now = useSessionUpload(item.id);
  const { step, line } = stepOf(item, item.status === "uploading" && now ? { ...now, progress: now.percent } : null);
  // One time for the whole way, the same as at its row.
  const soon = useReadyIn(item.id);
  const failed = itemState(item) === "failed";
  // An upload that stopped, or waits for space: no step runs, and the transcript's place says why (UploadPlace).
  if ((!step && !improving) || (step === "upload" && now && standsStill(now))) return null;
  const states = stepStates(step, improving, failed);
  const parts = progress ?? item.transcript?.final_progress;
  const far = improving ? percent : step === "upload" ? now?.percent ?? null : parts && parts.total >= 2 ? (parts.done / parts.total) * 100 : null;
  const words = (s: Step) => {
    const state = states[s];
    if (state === "active" && s === "upload" && line) return line;
    if (state === "active" && s === "transcribe") return transcribingLine(parts && { ...parts, eta_seconds: null });
    return stepWords(s, state === "failed" ? "waiting" : state, t);
  };
  const ask = async () => {
    setAsking(true);
    try {
      await api.notifyWhenReady(item.id);
      setAsked(true);
    } catch (e) {
      sayProblem(say, errorMessage(e));
    } finally {
      setAsking(false);
    }
  };
  return (
    <div className="el-rec-steps-row" data-testid="recording-steps">
      <ol className="el-rec-steps" aria-label={t("Progress")}>
        {STEPS.map((s) => (
          <li key={s} className={`el-rec-step el-rec-step--${states[s]}`} data-step={s} aria-current={states[s] === "active" ? "step" : undefined}>
            {states[s] === "done" ? <Icon icon={Icons.CheckIcon} />
              : <Ring size="line" value={states[s] === "active" ? far : null} still={now?.state === "queued"} label={s === "improve" && making ? making : stepWords(s, "active", t)} />}
            <span className="el-caption">{words(s)}</span>
            {states[s] === "done" && <span className="el-visually-hidden"> {t("(done)")}</span>}
          </li>
        ))}
      </ol>
      {(soon || step) && (
        // A line of its own, so it keeps its place while the words of the steps change.
        <div className="el-rec-steps__next">
          {soon && <span className="el-caption" data-testid="ready-in">{soon}</span>}
          {step && (asked
            ? <span className="el-caption el-secondary" role="status">{notifyAsked()}</span>
            : <Button size="sm" variant="quiet" icon={Icons.BellIcon} loading={asking} loadingLabel={t("Asking…")} onClick={() => void ask()}>{t("Notify me when ready")}</Button>)}
        </div>
      )}
    </div>
  );
}

/** Nothing of it goes on by itself in a moment: it stopped, or the account has no space for it. */
const standsStill = (now: UploadNow) => now.state === "failed" || now.state === "storage_full";

/**
 * The transcript's place until the server has the sound: what goes on, and that nobody has to wait here; or that the
 * upload stopped, why, and Try again; or that it waits for space, and the way to some. It had offered Transcribe, which
 * the server refuses until it has the sound. An imported file is transcribed by itself then; a call may have been saved
 * as audio only, so nothing is promised for it.
 */
export function UploadPlace({ item, say }: { item: Pick<LibraryItem, "id" | "file_name">; say: Say }) {
  const { t } = useT();
  const now = useSessionUpload(item.id);
  const [asking, setAsking] = useState(false);
  const again = async (id: string) => {
    setAsking(true);
    try {
      await api.uploadRetry(id);
    } catch (e) {
      sayProblem(say, errorMessage(e));
    } finally {
      setAsking(false);
    }
  };
  if (now?.state === "failed") {
    const stopped = stoppedLine(now);
    return (
      <EmptyState icon={Icons.ErrorIcon} title={t("Couldn't upload")} body={stopped.text}
        action={stopped.again && <Button variant="primary" loading={asking} loadingLabel={t("Starting…")} onClick={() => void again(now.id)}>{t("Try again")}</Button>} />
    );
  }
  if (now?.state === "storage_full") {
    return (
      <EmptyState icon={Icons.StorageIcon} title={t("Waiting for space")} body={t("When storage is full, new recordings stay on this computer until there's space, then upload.")}
        action={<Button variant="primary" onClick={openFreeUp}>{t("Free up space")}</Button>} />
    );
  }
  // The steps say how far it is; here stands only that the words come.
  return (
    <EmptyState icon={Icons.TranscriptIcon} body={now?.imported || item.file_name ? t("The transcript appears here when it is ready. You can keep working meanwhile.")
      : t("Waiting for the recording to finish uploading from the device that made it.")} />
  );
}

/**
 * Why the recording is in its project, when it wasn't moved there by hand: "Filed by contact" (its caller is one of the
 * project's contacts) or "Filed by rule: title contains Acme" (the project's filing rules are read to say which).
 */
export function FiledByLineV2({ item }: { item: Pick<LibraryItem, "id" | "title" | "source_app" | "filed_by" | "client"> }) {
  const { t } = useT();
  const projectId = item.client?.id ?? null;
  const byRule = item.filed_by === "rule" && !!projectId;
  const [rules, setRules] = useState<FilingRule[] | null>(null);
  useEffect(() => {
    setRules(null);
    if (!byRule || !projectId) return;
    let alive = true;
    api.clientRules(projectId).then((r) => alive && setRules(r?.data ?? []), () => alive && setRules([]));
    return () => {
      alive = false;
    };
  }, [byRule, projectId, item.id]);
  if (item.filed_by === "contact" && item.client) {
    const line = t("Filed by contact: the caller is one of :project's contacts", { project: item.client.name });
    return <p className="el-caption el-secondary" data-testid="filed-by" dir={lineDir(line)}>{line}</p>;
  }
  if (!byRule) return null;
  const line = filedByRuleText(item, rules);
  return <p className="el-caption el-secondary" data-testid="filed-by" dir={lineDir(line)}>{line}</p>;
}

/**
 * After an edit in a project's recording: "Always write X as Y for Acme?", one offer at a time. With md_people "Remember this
 * for Khalid?", and it says what a Yes does: the word is written so in every later text.
 */
export function LearnOfferV2({ offer, onAnswer }: { offer: LearnOffer; onAnswer: (yes: boolean) => void }) {
  const { t, rtl } = useT();
  const remembers = peopleNames();
  return (
    <div className="el-recording__offer" role="group" aria-label={remembers ? t("Remember this") : t("Always write it this way")}>
      {remembers ? (
        <span dir={rtl ? "rtl" : "ltr"}>
          {withParts(t("Remember this for :project? From now on “:from” is written “:to”."), { from: <bdi><b>{offer.from}</b></bdi>, to: <bdi><b>{offer.to}</b></bdi>, project: <bdi>{offer.client_name}</bdi> })}
        </span>
      ) : (
        <span dir={rtl ? "rtl" : "auto"}>{withParts(t("Always write :from as :to for :project?"), { from: <b>{offer.from}</b>, to: <b>{offer.to}</b>, project: offer.client_name })}</span>
      )}
      <Button size="sm" variant="primary" onClick={() => onAnswer(true)}>{t("Yes")}</Button>
      <Button size="sm" variant="quiet" onClick={() => onAnswer(false)}>{t("No")}</Button>
    </div>
  );
}

/** After an edit that typed new names or numbers: add them to the vocabulary, so the engine gets them right next time. With md_people: "Remember for Khalid:". */
export function VocabularyOfferV2({ terms, projectName, onAdd, onDismiss }: {
  terms: readonly string[];
  projectName: string | null;
  onAdd: (term: string) => void;
  onDismiss: () => void;
}) {
  const { t, rtl } = useT();
  if (!terms.length) return null;
  const remembers = peopleNames();
  const line = projectName ? t("Add to :project's vocabulary so the engine gets it right next time:", { project: projectName })
    : t("Add to the vocabulary so the engine gets it right next time:");
  const add = (term: string) => {
    if (!remembers) return t("Add :term to the vocabulary", { term });
    return projectName ? t("Remember “:term” for :project", { term, project: projectName }) : t("Remember “:term”", { term });
  };
  return (
    <div className="el-recording__offer" role="group" aria-label={remembers ? t("Remember for next time") : t("Add to the vocabulary")}>
      {remembers ? <span dir={rtl ? "rtl" : "ltr"}>{projectName ? withParts(t("Remember for :project:"), { project: <bdi>{projectName}</bdi> }) : t("Remember for next time:")}</span>
        : <span dir={lineDir(line)}>{line}</span>}
      {terms.map((term) => <Button key={term} size="sm" icon={Icons.PlusIcon} aria-label={add(term)} onClick={() => onAdd(term)}><span dir="auto">{term}</span></Button>)}
      <Button size="sm" variant="quiet" onClick={onDismiss}>{t("Not now")}</Button>
    </div>
  );
}
