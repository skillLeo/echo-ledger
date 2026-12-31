// Ask in the new look (ui_v2.ask, docs/v2/IA.md 4), the same as the phone's Ask v2: pick what to ask about, ask in
// your own words, get the answer with the recordings and files it comes from (a recording opens at its moment). The
// server answers per project today (`client_ask`, POST /api/clients/{id}/ask), so the scope is a project. "All
// recordings" isn't offered or mentioned at all until the server can ask across them. A plan without Ask (`ai_notes`)
// says so before anything is typed, with its way to the plans; what was written or answered before stays to be read. Its
// words are the window's language (D-261); the projects' names, the answer and its sources are as they are.
import { PanelToggle } from "../shell/NavRail";
import { useEffect, useRef, useState, useSyncExternalStore, type MouseEvent } from "react";
import { notifyWhenAway } from "../../lib/notify";
import { api, errorMessage, type AnswerCitation, type AnswerLanguage } from "../../lib/ipc";
import { timestamp } from "../../lib/format";
import { isConnectionText } from "../../lib/connection";
import { Banner, Button, Card, EmptyState, Icons, List, ListRow, ListSection, Loading, Segmented, Select, Skeleton, TextArea } from "../components";
import { t, useLanguage, wordsIn, type Lang } from "../../i18n";
import { LockedChip, useLocked } from "../../views/main/Upgrade";
import { AnswerFeedback } from "./AnswerFeedback";
import { createAskMemory, type AskMemory, type AskState } from "./askMemory";

/** What a failed Ask says offline, and otherwise when the reason isn't written for people: in the window's language or `lang`. */
export const offlineWords = (lang?: Lang): string => wordsIn(lang).t("The answer couldn't be made. Check the internet connection and try again.");
export const tryAgainWords = (lang?: Lang): string => wordsIn(lang).t("The answer couldn't be made. Try again.");
/** Their English. */
export const OFFLINE = offlineWords("en");
export const TRY_AGAIN = tryAgainWords("en");
/** The core's words that aren't written for people (lib/ipc errors, src-tauri error.rs). */
const TECHNICAL = /^(Server returned|Audio error|I\/O error|Data error|Tauri error|Something went wrong|The speech engine could not be reached)/;

/**
 * What a failed Ask says: the connection only when offline; the server's own sentence when it is written for people
 * (the month's AI budget, AI not set up, a question too short); otherwise "Try again". The app's own words are the
 * window's language.
 */
export function askFailureWords(e: unknown, online: boolean = typeof navigator === "undefined" ? true : navigator.onLine): string {
  const text = errorMessage(e);
  if (!online || isConnectionText(text)) return offlineWords();
  if (TECHNICAL.test(text)) return tryAgainWords();
  // The server's own sentence, in the window's language where the catalogue has it.
  return t(text);
}

/** A source's value: the moment of a call ("12:40"), the page of a file ("Page 3", in the window's language). */
export function citationValue(c: AnswerCitation): string | undefined {
  if (c.type === "call" && c.at_ms != null) return timestamp(c.at_ms);
  if (c.type === "file" && c.page != null) return t("Page :page", { page: c.page });
  return undefined;
}

export type AskV2Props = {
  projects: { id: string; name: string }[];
  /** The project to start on (opened from a project's page). */
  initialProjectId?: string | null;
  /** A question to start from (the title row's search: Ask about "…"). */
  initialQuestion?: string;
  onOpenAt: (sessionId: string, atMs: number) => void;
  onOpenProject: (projectId: string) => void;
  onLibrary: () => void;
  /** Inside a project's page: no page title and no project choice (it asks that project). */
  embedded?: boolean;
  /** Ask `initialQuestion` at once (the project Overview's Ask box). */
  askNow?: boolean;
  /** Where the question and its answer stand while the page is closed; without it they go with the page. */
  memory?: AskMemory;
};

/**
 * The answer languages the server takes (POST /api/clients/{id}/ask: en | roman_urdu); Urdu script waits for it. Their
 * names are the window's language (انگریزی, رومن اردو), read when shown.
 */
const LANGUAGES: { value: AnswerLanguage; label: string }[] = [
  { value: "en", get label() { return t("English"); } },
  { value: "roman_urdu", get label() { return t("Roman Urdu"); } },
];

export function AskV2({ projects, initialProjectId = null, initialQuestion = "", onOpenAt, onOpenProject, onLibrary, embedded = false, askNow = false, memory }: AskV2Props) {
  useLanguage();
  const [own] = useState(() => createAskMemory({ projectId: initialProjectId, question: initialQuestion }));
  const held = memory ?? own;
  const { projectId, question, language, ...now } = useSyncExternalStore(held.watch, held.read);
  const [copied, setCopied] = useState(false);
  const [inQuestion, setInQuestion] = useState(false);
  // Only when the server's answer says the plan leaves Ask out: not read yet, offline or an older server locks nothing.
  const locked = useLocked("ai_notes");
  const picked = projects.find((p) => p.id === projectId);
  const chosen = picked ?? projects[0] ?? null;
  // An answer is about the project it was asked of: when that one is gone, it is no answer about the first one.
  const state: AskState = projectId === null || picked ? now.state : { kind: "idle" };
  // Whether the server has AI set up, read from the chosen project's workspace: said before anything is asked.
  const [aiReady, setAiReady] = useState<boolean | null>(null);
  useEffect(() => {
    setAiReady(null);
    if (!chosen) return;
    let live = true;
    api.clientWorkspace(chosen.id).then((r) => live && setAiReady(r?.data?.ai?.configured !== false), () => live && setAiReady(null));
    return () => {
      live = false;
    };
  }, [chosen?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  // The Overview's question is asked once, as soon as the page is up (ask is made below, after the empty state).
  const askRef = useRef<(() => Promise<void>) | null>(null);
  useEffect(() => {
    if (askNow && initialQuestion.trim()) void askRef.current?.();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  // The cursor stands in the question when Ask opens, as in every chat: what is typed at once is the question, and no
  // letter of it is a shortcut of the window. A press on a project or a language gives it back; who picks them with the
  // keyboard (a click without a pointer has detail 0) stays there. Inside a project's page the tabs keep the focus.
  const box = useRef<HTMLDivElement>(null);
  const toQuestion = () => {
    const field = box.current?.querySelector("textarea");
    field?.focus();
    field?.setSelectionRange(field.value.length, field.value.length);
  };
  const none = projects.length === 0;
  // The plan can bring Ask while the page is open, under the upgrade sheet too: the cursor is then taken from nobody.
  const wasLocked = useRef(false);
  useEffect(() => {
    if (locked) wasLocked.current = true;
    if (embedded || none || locked) return;
    if (wasLocked.current && document.activeElement && document.activeElement !== document.body) return;
    toQuestion();
  }, [embedded, none, locked]);
  const pressed = (e: MouseEvent) => {
    if (e.detail > 0 && e.target instanceof Element && e.target.closest('[role="option"], [role="radio"]')) toQuestion();
  };
  // Another project: the answer on screen was about the last one.
  const choose = (id: string) => {
    held.put(id === chosen?.id ? { projectId: id } : { projectId: id, state: { kind: "idle" } });
  };

  // A plan without Ask says that first: projects alone would not bring it.
  if (none && !locked) {
    return (
      <div className="el-page el-page--narrow" data-v2="ask">
        <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{t("Ask")}</h1></header>
        <EmptyState icon={Icons.FolderIcon} title={t("No projects yet")}
          body={t("Ask works on a project's recordings. Put recordings in a project from Library first.")}
          action={<Button onClick={onLibrary}>{t("Open Library")}</Button>} />
      </div>
    );
  }

  const ask = async () => {
    if (locked || !chosen || !question.trim() || aiReady === false) return;
    const asking: AskState = { kind: "asking" };
    held.put({ projectId: chosen.id, state: asking });
    setCopied(false);
    // It comes also while the page is closed; one that was put away meanwhile (another project) stays away.
    const answered = (state: AskState) => { if (held.read().state === asking) held.put({ state }); };
    try {
      const q = question.trim();
      const r = await api.askClient(chosen.id, q, language);
      answered(r?.data ? { kind: "answer", answer: r.data } : { kind: "failed", words: tryAgainWords() });
      // Asked, then looked elsewhere: the answer says it is ready (classic's).
      if (r?.data) void notifyWhenAway(t("Answer ready"), q);
    } catch (e) {
      answered({ kind: "failed", words: askFailureWords(e) });
    }
  };
  askRef.current = ask;

  return (
    <div className={embedded ? "el-ask el-ask--embedded" : "el-page el-page--narrow"} data-v2="ask" ref={box} onClick={pressed}>
      {!embedded && <header className="el-page__head"><PanelToggle /><h1 className="el-title-l">{t("Ask")}</h1></header>}
      <Card className="el-form">
        {locked && <LockedChip feature="ai_notes" label={embedded ? t("Ask: answers about this project, from its recordings and files") : t("Ask: answers about your projects, from their recordings and files")} />}
        {locked && <span className="el-secondary" role="status">{t("Not in your plan")}</span>}
        {!locked && !embedded && <div className="el-field">
          {/* Projects only: asking across all recordings comes when the server can; until then it isn't offered at all. */}
          <Select label={t("Ask about")} value={chosen?.id ?? ""} onChange={choose} options={projects.map((p) => ({ value: p.id, label: p.name }))} />
        </div>}
        {/* The project's choice is away under the lock: a kept answer still says which one it is about. */}
        {locked && !embedded && chosen && (state.kind === "asking" || state.kind === "answer") && (
          <span className="el-caption" dir="auto">{t("Project: :name", { name: chosen.name })}</span>
        )}
        {/* One field, locked or not: a lock that comes while someone types leaves the cursor in it, so no next letter is
            a shortcut of the window. Under the lock it only holds what was written, and an empty one goes with the cursor. */}
        {(!locked || !!question.trim() || inQuestion) && (
          <TextArea label={t("Your question")} value={question} placeholder={locked ? undefined : t("What did Bilal Traders agree on payment?")} rows={3} readOnly={locked}
            onFocus={() => setInQuestion(true)} onBlur={() => setInQuestion(false)}
            onChange={(e) => held.put({ question: e.target.value })}
            onKeyDown={(e) => { if (e.key === "Enter" && (e.metaKey || e.ctrlKey)) void ask(); }} />
        )}
        {!locked && <div className="el-ask__row">
          <div className="el-field">
            <span className="el-field__label">{t("Answer in")}</span>
            <Segmented label={t("Answer in")} options={LANGUAGES} value={language} onChange={(language) => held.put({ language })} />
          </div>
          <Button variant="primary" disabled={!question.trim() || aiReady === false} loading={state.kind === "asking"} loadingLabel={t("Asking")} onClick={() => void ask()}>{t("Ask")}</Button>
        </div>}
      </Card>
      {!locked && aiReady === false && (
        <Banner tone="warning" icon={Icons.WarningIcon} testId="ask-no-ai">
          {t("Ask needs AI set up on the server. Ask the person who runs the console to set it up.")}
        </Banner>
      )}

      {!locked && state.kind === "idle" && (
        <EmptyState icon={Icons.AskIcon} title={t("Ask your recordings")} body={t("Pick a project, then ask in your own words. Answers say which recording they come from.")} />
      )}
      {state.kind === "asking" && (
        <Loading label={t("Asking")}><Card className="el-form"><Skeleton width="long" /><Skeleton width="full" /><Skeleton width="medium" /></Card></Loading>
      )}
      {!locked && state.kind === "failed" && (
        <Banner tone="danger" icon={Icons.ErrorIcon} action={<Button size="sm" onClick={() => void ask()}>{t("Ask")}</Button>}>
          {state.words}
        </Banner>
      )}
      {state.kind === "answer" && (
        <section className="el-group" aria-label={t("Answer")}>
          <Card className="el-form">
            <p className="el-ask__answer" dir="auto" aria-live="polite">{state.answer.answer}</p>
            <span>
              <Button size="sm" variant="quiet" icon={Icons.CopyIcon}
                onClick={() => void navigator.clipboard.writeText(state.answer.answer).then(() => setCopied(true), () => setCopied(false))}>
                {copied ? t("Copied") : t("Copy answer")}
              </Button>
              <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Clear the answer")} onClick={() => held.put({ state: { kind: "idle" } })} />
            </span>
            {/* Helpful, Not helpful, Report this answer: a new answer starts afresh. */}
            <AnswerFeedback key={state.answer.answer} surface="ask" answer={state.answer.answer} />
          </Card>
          {state.answer.citations.length > 0 && (
            <Card>
              {/* Where the answer comes from: its sources (ur.json's "From" is ماخذ). */}
              <List label={t("From")} className="el-group__rows">
                <ListSection title={t("From")} />
                {state.answer.citations.map((c, i) => (
                  <ListRow key={`${c.session_id ?? c.file_id ?? c.title}-${i}`} compact iconStyle="plain"
                    icon={c.type === "file" ? Icons.FolderIcon : Icons.PlayIcon}
                    title={c.title} meta={c.quote?.trim() || undefined} value={citationValue(c)} chevron
                    onClick={c.type === "call" && c.session_id ? () => onOpenAt(c.session_id!, c.at_ms ?? 0)
                      : c.type === "file" && chosen ? () => onOpenProject(chosen.id) : undefined} />
                ))}
              </List>
            </Card>
          )}
        </section>
      )}
    </div>
  );
}
