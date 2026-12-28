// Screen help on the Call Assistant card (wireframe 7.7, V23-18). Only while screen help is on for this call: a row
// with [Look at screen] and, beside it, what it looks at with Change. A press shows at once the line to say while it
// looks, then the last look's line (its small picture, what and when, Not saved, Keep and Look closer) and the answer:
// Say in large type with its ⟦key words⟧ tinted, Code in monospace blocks (left to right, language, Copy, 14 lines then
// Show all, and a line to check it before running it), a change laid out as steps for the person, and the chips that
// ask again about the same picture. The first time it is turned on, the sheet's three lines; after the call, the list
// of this call's answers with Copy all. Errors read from hintCodes.ts. Off, nothing of it is on the card. Drawn from
// props only (useScreenHelp feeds it), so the screenshots and the tests draw it as the card does.
import { useCallback, useContext, useEffect, useId, useLayoutEffect, useRef, useState, type FormEvent, type MutableRefObject } from "react";
import { fieldDir, lineDir, t, tc } from "../../../i18n";
import { formatTime } from "../../../lib/format";
import { LucideFolderInputIcon } from "../../../components/Icons";
import { Button, Icon, Icons, Segmented } from "../../components";
import { EarlierOpen } from "../earlierOpen";
import { setHeightVar, useShortCard } from "../cardSize";
import { SCREEN_CODES, screenCode } from "../hintCodes";
import { ScreenHelpSheet } from "./ScreenHelpSheet";
import { AppliedChanges, NO_CHANGES, ProjectChange, type ProjectChanges } from "./ProjectChange";
import {
  HELP_KEYS_TAKEN, ONE_LINE, QUICK_LOOK, SECRET_QUESTION, UNREAD_QUESTION, blockTitle, changeWords, changesData, codeLines, copyAllText, keyWordParts,
  editsId, stripMarks, windowWords,
  type Again, type Answers, type CodeBlock, type Edit, type FileHit, type Pickable, type ScreenAnswer, type ScreenHelpState,
} from "./screenHelp";
import "./screenHelp.css";

export type ScreenHelpActions = {
  onTurnOff: () => void;
  /** The first-time sheet answered: Turn on, or Not now. */
  onSheetDone: (turnOn: boolean) => void;
  /** Change opened its menu: the windows are read again. */
  onOpenWindows: () => void;
  onPick: (id: number) => void;
  /** Choose another window: the system's picker (the list stays when there is none). */
  onPickSystem: () => void;
  onLook: (question: string) => void;
  /** Look closer: the window again in a larger picture (one more look). */
  onLookCloser: () => void;
  /** A chip on answer `of`, or Go deeper: the same picture asked again. */
  onAgain: (kind: Again, of: string) => void;
  /** Keep: the last look's picture as a screen moment of the running recording. */
  onKeep: () => void;
  /** After the secrets question: the same look, sent as it is. */
  onSendAnyway: () => void;
  /** Don't send: the look asked about is forgotten. */
  onDropLook: () => void;
  onAllowCapture: () => void;
  onConnectFolder: () => void;
  onForgetFolder: () => void;
  onSearch: (query: string) => void;
  onPin: (path: string, pinned: boolean) => void;
  onCopy: (text: string) => void;
  /** `shown`: the hash of the files shown; `confirmed`: the second click after the warning. */
  onApply: (requestId: string, shown: string, confirmed?: boolean) => void;
  onUndo: (requestId: string) => void;
  onPlans: () => void;
  /** The Ask field is in use (`on`: a press on it) or done with (Esc, sent, left, gone): the card takes the keyboard only
   * meanwhile (it never does otherwise, so the app in front keeps it during the call). */
  onKeyboard?: (on: boolean) => void;
};

export type ScreenHelpPanelProps = {
  state: ScreenHelpState;
  answers: Answers;
  /** The plan has no screen help: the plan that brings it (its name). */
  locked: { plan: string } | null;
  /** The `ca_project_folder` flag is on. */
  folderShown: boolean;
  folderLocked: { plan: string } | null;
  /** The first-time sheet is showing (screen help was turned on for the first time). */
  sheet: boolean;
  /** The call ended: only the list of its answers, with Copy all. */
  ended?: boolean;
  /** The feature's name as the card says it (Call Assistant). */
  name?: string;
  /** The windows of Change's menu (null while read). */
  windows: Pickable[] | null;
  /** The connected folder's changes: each answer's diff before Apply, why an Apply or Undo didn't happen, and the
   * answer whose Apply waits for its second click (useProjectChanges). */
  changes?: ProjectChanges;
  hits: FileHit[] | null;
  /** Where the answer's chips are ([`panelChips`]): the panel's own four (the card before v2), the three of card v2's one
   * row under this answer while it is the latest ("here"), or none while the card's answer is ("card"). */
  chips?: PanelChips;
  /** What the running request is, when the card asks too (its chips): a look or a chip about the last answer. */
  asked?: MutableRefObject<Asked>;
  actions: ScreenHelpActions;
};

/** What a running request asked: a new look, or a chip about the last answer. */
export type Asked = "look" | "again" | null;

/** Where screen help's answer has its chips (pure): see [`ScreenHelpPanelProps.chips`]. */
export type PanelChips = "own" | "here" | "card";
export function panelChips(cardV2: boolean, screenLast: boolean): PanelChips {
  return !cardV2 ? "own" : screenLast ? "here" : "card";
}

function Say({ text, small = false }: { text: string; small?: boolean }) {
  return (
    <p className={`el-sh__say${small ? " el-sh__say--small" : ""}`} dir={lineDir(stripMarks(text))}>
      {keyWordParts(text).map((p, i) => (p.key ? <mark key={i} className="el-sh__key">{p.text}</mark> : <span key={i}>{p.text}</span>))}
    </p>
  );
}

/** See plans, in an upgrade or limit line: a link to the plans, never mistaken for the line's words. */
function PlansLink({ onPlans }: { onPlans: () => void }) {
  return <Button size="sm" variant="quiet" className="el-sh__plans" onClick={onPlans}>{t("See plans")}</Button>;
}

/**
 * A code block: its file (or language) and its language, Copy (always the whole code), the code left to right and never
 * wrapped, its first 14 lines then Show all, and the line to check it before running it (amber when it changes data).
 */
function CodeBox({ block, onCopy }: { block: CodeBlock; onCopy: (text: string) => void }) {
  const [all, setAll] = useState(false);
  const lines = codeLines(block.code, all);
  const title = blockTitle(block);
  const data = changesData(block.code);
  return (
    <figure className="el-sh__file">
      <figcaption className="el-sh__file-head" dir="ltr">
        <span className="el-sh__file-name" dir="ltr">{title}</span>
        {block.language && block.language !== title && <span className="el-sh__lang" dir="ltr">{block.language}</span>}
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => onCopy(block.code)}>{t("Copy")}</Button>
      </figcaption>
      {block.note && <p className="el-sh__note el-caption" dir="auto">{block.note}</p>}
      <pre className="el-sh__code el-sh__code--nowrap" dir="ltr"><code data-language={block.language || undefined}>{lines.shown}</code></pre>
      {lines.hidden > 0 && (
        <Button size="sm" variant="quiet" className="el-sh__more" onClick={() => setAll(true)}>{t("Show all (:count lines)", { count: lines.total })}</Button>
      )}
      <p className={`el-sh__check el-caption${data ? " el-sh__check--data" : ""}`}>
        {data ? t("This changes data. Check it before you run it.") : t("Check before you run it.")}
      </p>
    </figure>
  );
}

/** A path as the folder names it, for comparing a code block's file with an edit's (`./a\\b.php` is `a/b.php`). */
const samePath = (path: string) => path.replace(/\\/g, "/").replace(/^(\.\/)+/, "").trim();

/** A change to a file that exists, when it can't be applied here (no folder connected now): Copy only. */
function CopyOnlyEdit({ edit, onCopy }: { edit: Edit; onCopy: (text: string) => void }) {
  return (
    <figure className="el-sh__file">
      <figcaption className="el-sh__file-head" dir="ltr">
        <span className="el-sh__file-name" dir="ltr">{edit.path}</span>
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => onCopy(edit.replace)}>{t("Copy")}</Button>
      </figcaption>
      <p className="el-sh__note el-caption">{t("A change to a file you have. Copy it into your editor.")}</p>
      <pre className="el-sh__code el-sh__diff" dir="ltr">
        <span className="el-sh__line el-sh__line--removed">{edit.find}{"\n"}</span>
        <span className="el-sh__line el-sh__line--added">{edit.replace}</span>
      </pre>
    </figure>
  );
}

/**
 * Apply to my project (V23-29): with the folder connected, the answer's change as a diff first (ProjectChange), then
 * Apply writes exactly that, and Undo puts it back. Without a folder, its edits are Copy only.
 */
function ApplyRow({ answer, state, changes, actions }: { answer: ScreenAnswer; state: ScreenHelpState; changes: ProjectChanges; actions: ScreenHelpActions }) {
  // A chip's answer keeps the change of the answer it rewrote: its diff, Apply and Undo go by that id.
  const id = editsId(answer);
  const edits = answer.edits ?? [];
  if (!state.folder || !state.appliable.includes(id)) {
    const created = answer.plan.some((p) => p.change.trim().toLowerCase() === "new");
    return (
      <>
        {edits.filter((e) => e.find).map((e, i) => <CopyOnlyEdit key={`${e.path}-${i}`} edit={e} onCopy={actions.onCopy} />)}
        {!state.folder && created && <p className="el-caption">{t("Connect your project folder to add the new files.")}</p>}
      </>
    );
  }
  return (
    <ProjectChange id={id} folder={state.folder.name} edits={edits} preview={changes.previews[id]} applied={state.applied.includes(id)}
      confirming={changes.confirming === id} busy={changes.busy != null} error={changes.errors[id] ?? null} onApply={(hash, confirmed) => actions.onApply(id, hash, confirmed)}
      onUndo={() => actions.onUndo(id)} onCopy={actions.onCopy} />
  );
}

/** The answer's chips: they change what is said, or Go deeper; the same picture each time, never a new one. Card v2's
 * row has the three (Explain in Urdu is its ⋯'s Screen answer in Urdu). */
const CHIPS: readonly { kind: Again; words: () => string }[] = [
  { kind: "shorter", words: () => t("Shorter") },
  { kind: "detailed", words: () => t("More detail") },
  { kind: "urdu", words: () => t("Explain in Urdu") },
  { kind: "deeper", words: () => t("Go deeper") },
];
const ROW_CHIPS = CHIPS.filter((chip) => chip.kind !== "urdu");

function AnswerView({ answer, state, changes, actions, onAgain, working, chips }: { answer: ScreenAnswer; state: ScreenHelpState; changes: ProjectChanges; actions: ScreenHelpActions; onAgain: (kind: Again) => void; working: boolean; chips: PanelChips }) {
  const held = (state.asks_again ?? []).includes(answer.suggestion_id);
  const hasCode = answer.code.length > 0 || answer.plan.length > 0;
  const [view, setView] = useState<"say" | "code">("say");
  const stepsId = useId();
  const greyedId = useId();
  const shown = hasCode ? view : "say";
  const laidOut = !!answer.where || answer.plan.length > 0;
  // With the folder connected, a file the change writes shows as its diff only, never as a code block as well.
  const diffed = !!state.folder && state.appliable.includes(editsId(answer));
  const edited = new Set((answer.edits ?? []).map((e) => samePath(e.path)));
  const blocks = diffed ? answer.code.filter((b) => !b.file_hint || !edited.has(samePath(b.file_hint))) : answer.code;
  const cut = answer.truncated && <p className="el-caption" role="note">{t("The code may be cut off: ask again for the rest")}</p>;
  return (
    <div className="el-sh__answer">
      {/* Say or Code; each code block has its own Copy, and what to say is read out, never copied from here. */}
      {hasCode && (
        <div className="el-sh__tabs">
          <Segmented label={t("Answer")} value={shown} onChange={setView}
            options={[{ value: "say", label: t("Say") }, { value: "code", label: t("Code") }]} />
        </div>
      )}
      {shown === "say" ? (
        <div aria-live="polite" aria-busy={answer.partial || undefined}>
          <Say text={answer.say} />
        </div>
      ) : laidOut ? (
        <>
        <p className="el-caption el-sh__steps-label" id={stepsId}>{t("Steps (for you, not to read out)")}</p>
        <ol className="el-sh__steps" aria-labelledby={stepsId}>
          {answer.where && (
            <li>
              <h3 className="el-caption">{t("Where it goes")}</h3>
              <p dir="auto">{answer.where}</p>
            </li>
          )}
          <li>
            <h3 className="el-caption">{t("The change")}</h3>
            {answer.plan.length > 0 && (
              <ul className="el-sh__plan" aria-label={t("Files to change")}>
                {answer.plan.map((f) => <li key={f.file}><span dir="ltr">{f.file}</span> <span className="el-caption"><bdi>{changeWords(f.change, t)}</bdi></span></li>)}
              </ul>
            )}
            {blocks.map((block, i) => <CodeBox key={i} block={block} onCopy={actions.onCopy} />)}
            {cut}
            <ApplyRow answer={answer} state={state} changes={changes} actions={actions} />
          </li>
        </ol>
        <div className="el-sh__said">
          <h3 className="el-caption">{t("What to say")}</h3>
          <Say text={answer.say} />
        </div>
        </>
      ) : (
        <>
          {answer.code.map((block, i) => <CodeBox key={i} block={block} onCopy={actions.onCopy} />)}
          {cut}
        </>
      )}
      {/* Only while the look it answered is still held (five minutes): the chips ask about exactly that one. Card v2's
          three are here while this answer is the latest (D3: one row), greyed once its look is no longer held. */}
      {((chips === "own" && held) || chips === "here") && (
        <div className="el-sh__chips" role="group" aria-label={t("Change this answer")} aria-describedby={held ? undefined : greyedId} data-testid="screen-help-chips">
          {(chips === "here" ? ROW_CHIPS : CHIPS).map((chip) => (
            <Button key={chip.kind} size="sm" disabled={!held || !!answer.partial || state.busy} aria-describedby={held ? undefined : greyedId} onClick={() => onAgain(chip.kind)}>{chip.words()}</Button>
          ))}
        </div>
      )}
      {/* Greyed: its look is no longer held, so only a new look can change it. */}
      {chips === "here" && !held && <p id={greyedId} className="el-caption el-sh__chips-note" data-testid="screen-help-chips-note">{t("Look again to change this answer")}</p>}
      {/* Under the chips, so nothing above them moves while a chip's answer is coming. */}
      {working && <p className="el-caption el-sh__working" role="status">{t("Working on a better answer…")}</p>}
    </div>
  );
}

/** The last look: its small picture (larger on a press), what and when, Not saved or Kept, Keep when it can, Look closer. */
function LookedLine({ state, actions }: { state: ScreenHelpState; actions: ScreenHelpActions }) {
  const [large, setLarge] = useState(false);
  const looked = state.looked;
  if (!looked) return null;
  const words = t("Looked at: :window", { window: windowWords(looked.window, t) });
  return (
    <div className="el-sh__looked-block">
      <div className="el-sh__looked el-sh__row">
        {looked.thumb && (
          <button type="button" className="el-sh__thumb" aria-label={t("Show the picture larger")} aria-expanded={large} onClick={() => setLarge((l) => !l)}>
            <img src={looked.thumb} alt="" />
          </button>
        )}
        <span className="el-caption el-sh__looked-words">
          <bdi>{words}</bdi> · <bdi dir="auto">{formatTime(new Date(looked.at_ms))}</bdi>{!looked.kept && <> · <span className="el-sh__nowrap">{t("Not saved")}</span></>}
        </span>
        {/* Keep's place at the row's end: Keep, busy while the recording stores it, then Kept in its place. Look closer
            stays last, greyed while a look runs, so a second click never lands on something else. */}
        {looked.kept ? (
          <span className="el-caption el-sh__kept" role="status"><Icon icon={Icons.CheckIcon} />{t("Kept in screen moments")}</span>
        ) : (looked.keep || looked.keeping) && (
          <Button size="sm" variant="quiet" loading={!!looked.keeping} onClick={actions.onKeep}>{t("Keep")}</Button>
        )}
        {state.window && <Button size="sm" variant="quiet" disabled={state.busy} onClick={actions.onLookCloser}>{t("Look closer")}</Button>}
      </div>
      {large && looked.thumb && <img className="el-sh__picture" src={looked.thumb} alt={words} />}
    </div>
  );
}

/** After the call: this call's answers (the time, what was looked at, what to say and the code), Copy all. */
function AfterCall({ answers, actions }: { answers: Answers; actions: ScreenHelpActions }) {
  const id = useId();
  const list = answers.list.filter((a) => !a.partial);
  if (list.length === 0) return null;
  return (
    <section className="el-sh el-sh--after" aria-labelledby={id}>
      <div className="el-sh__row">
        <h2 className="el-sh__after-title" id={id}>{t("Screen help answers from this call (:count)", { count: list.length })}</h2>
        <span className="el-sh__spacer" />
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => actions.onCopy(copyAllText(list))}>{t("Copy all")}</Button>
      </div>
      <p className="el-caption">{t("We don't save these answers. They stay here until you close the card.")}</p>
      <ol className="el-sh__after">
        {list.map((a) => (
          <li key={a.suggestion_id}>
            {(a.at != null || a.source) && (
              <p className="el-caption">{[a.at != null ? formatTime(new Date(a.at)) : null, a.source].filter(Boolean).join(" · ")}</p>
            )}
            <Say text={a.say} small />
            {a.code.map((block, i) => <CodeBox key={i} block={block} onCopy={actions.onCopy} />)}
          </li>
        ))}
      </ol>
    </section>
  );
}

function Folder({ state, locked, planSaid = false, hits, changes, shown, actions }: { state: ScreenHelpState; locked: { plan: string } | null; planSaid?: boolean; hits: FileHit[] | null; changes: ProjectChanges; shown: string | null; actions: ScreenHelpActions }) {
  const [searching, setSearching] = useState(false);
  const [query, setQuery] = useState("");
  const id = useId();
  // Unconnected (or not in the plan), the folder's row is the panel's foot: always whole under what scrolls (on a short
  // card, at the end of what scrolls, so the look's answer has the room).
  if (locked) {
    return (
      <p className="el-sh__upgrade el-sh__foot">
        <span>{t("Connect project folder comes with :plan.", { plan: locked.plan })}</span>
        <PlansLink onPlans={actions.onPlans} />
      </p>
    );
  }
  if (!state.folder) {
    return (
      <div className="el-sh__row el-sh__foot">
        <Button size="sm" variant="quiet" icon={LucideFolderInputIcon} onClick={actions.onConnectFolder}>{t("Connect project folder")}</Button>
        <span className="el-caption">{t("Read-only. Only your Apply changes a file.")}</span>
      </div>
    );
  }
  return (
    <div className="el-sh__folder">
      <div className="el-sh__row">
        <span className="el-sh__folder-name"><span dir="auto">{state.folder.name}</span> <span className="el-caption">{tc(":count file|:count files", state.folder.files)}</span></span>
        <Button size="sm" variant="quiet" icon={Icons.SearchIcon} aria-expanded={searching} onClick={() => setSearching((s) => !s)}>{t("Search files")}</Button>
        <Button size="sm" variant="quiet" onClick={actions.onForgetFolder}>{t("Disconnect")}</Button>
      </div>
      {/* The plan has no project folder (the relay said so): its line with See plans, never "No Go deeper left"; not
          while the look's own error line says it. */}
      {state.folder_locked ? (
        !planSaid && (
          <p className="el-sh__upgrade" role="status">
            <span>{t("Connect project folder isn't in your plan.")}</span>
            <PlansLink onPlans={actions.onPlans} />
          </p>
        )
      ) : (
        <p className="el-caption" role={state.files_off ? "status" : undefined}>
          {state.files_off ? t("No Go deeper left: looks go without your files.") : t("When a look sends your files, it uses one Go deeper.")}
        </p>
      )}
      <AppliedChanges changes={state.applied_changes ?? []} shown={shown} busy={changes.busy ?? null} errors={changes.errors} onUndo={actions.onUndo} />
      {searching && (
        <>
          <div className="el-input el-search" role="search">
            <label htmlFor={id} className="el-visually-hidden">{t("Search files")}</label>
            <input id={id} dir={fieldDir(query, t("File name or code"))} value={query} placeholder={t("File name or code")}
              onChange={(e) => { setQuery(e.target.value); actions.onSearch(e.target.value); }} />
          </div>
          {hits && (
            hits.length === 0 ? <p className="el-caption">{t("No files match.")}</p> : (
              <ul className="el-sh__hits" aria-label={t("Files")}>
                {hits.map((h) => {
                  const pinned = state.pinned.includes(h.path);
                  return (
                    <li key={h.path}>
                      <button type="button" className="el-sh__hit" aria-pressed={pinned} onClick={() => actions.onPin(h.path, !pinned)}>
                        <span dir="ltr" className="el-sh__hit-path">{h.path}{h.line ? `:${h.line}` : ""}</span>
                        {h.text && <span dir="ltr" className="el-caption el-sh__hit-text">{h.text}</span>}
                        {pinned && <span className="el-caption">{t("Goes with your next question and uses one Go deeper")}</span>}
                      </button>
                    </li>
                  );
                })}
              </ul>
            )
          )}
        </>
      )}
    </div>
  );
}

/** Brings the looked line (else the line to say, or the answer) in `middle` to the top of what scrolls: the middle, or
 * the panel when it scrolls as a whole (the smallest card); at once under reduced motion. */
function lookedToTop(middle: HTMLElement) {
  const target = middle.querySelector(".el-sh__looked-block") ?? middle.querySelector(".el-sh__say, .el-sh__answer");
  if (!target) return;
  const scrolls = (el: Element | null): el is HTMLElement =>
    el instanceof HTMLElement && el.scrollHeight > el.clientHeight + 1 && /(auto|scroll)/.test(getComputedStyle(el).overflowY);
  const scroller = [middle, middle.closest(".el-sh")].find(scrolls);
  if (!scroller) return;
  const top = scroller.scrollTop + target.getBoundingClientRect().top - scroller.getBoundingClientRect().top - (parseFloat(getComputedStyle(scroller).paddingTop) || 0);
  const instant = typeof window.matchMedia === "function" && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  scroller.scrollTo?.({ top: Math.max(0, top), behavior: instant ? "auto" : "smooth" });
}

export function ScreenHelpPanel({ state, answers, locked, folderShown, folderLocked, sheet, ended = false, name, windows, changes = NO_CHANGES, hits, chips = "own", asked: askedBy, actions }: ScreenHelpPanelProps) {
  const [menu, setMenu] = useState(false);
  const [question, setQuestion] = useState("");
  const questionId = useId();
  // The card's Earlier answers are open: only the row (and what asks for an answer) stays, so the list has the room.
  const { open: folded, close: unfold } = useContext(EarlierOpen);
  const short = useShortCard();
  const askHint = state.window ? t("Ask about this window (optional)") : t("Ask for code, SQL or logic");
  const latest = answers.list[answers.list.length - 1] ?? null;
  const ownAsked = useRef<Asked>(null);
  // What the running request is: a new look (the line to say shows at once, in the last answer's place) or a chip asked
  // about the last one (that answer stays, a better one is coming). A look started by its keys is a look too.
  // Read as it is drawn, so the line to say is there in the same frame as the press.
  const asked = askedBy ?? ownAsked;
  const runningRef = useRef<{ kind: "look" | "again"; before: string | null } | null>(null);
  if (state.busy && !runningRef.current) runningRef.current = { kind: asked.current ?? "look", before: latest?.suggestion_id ?? null };
  if (!state.busy && runningRef.current) {
    runningRef.current = null;
    asked.current = null;
  }
  const running = runningRef.current;
  // The middle (the look and its answer) never has less than the looked line (and what else stands above the answer)
  // and two lines of the answer: that height, as drawn (Urdu's taller lines, a wrapped line too), for screenHelp.css's
  // minimum. Read again when anything in it changes size or comes and goes (the card's width, a font arriving, the
  // answer coming), never on the middle's own size, which that minimum sets. One watch for as long as the middle shows.
  const middleEl = useRef<HTMLDivElement | null>(null);
  const unwatch = useRef<(() => void) | null>(null);
  const middle = useCallback((el: HTMLDivElement | null) => {
    unwatch.current?.();
    unwatch.current = null;
    middleEl.current = el;
    if (!el) return;
    let alive = true;
    const measure = () => {
      if (!alive) return;
      const answer = el.querySelector(".el-sh__answer") ?? el.querySelector(".el-sh__say");
      const head = answer ? answer.getBoundingClientRect().top - el.getBoundingClientRect().top + el.scrollTop : 0;
      setHeightVar(el, "--el-sh-head", head > 0 ? head : null);
    };
    const resized = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(measure);
    const watch = () => {
      resized?.disconnect();
      for (const child of el.children) resized?.observe(child);
      measure();
    };
    const changed = typeof MutationObserver === "undefined" ? null : new MutationObserver(watch);
    changed?.observe(el, { childList: true });
    watch();
    void document.fonts?.ready.then(measure);
    unwatch.current = () => {
      alive = false;
      resized?.disconnect();
      changed?.disconnect();
    };
  }, []);
  // A new look: the line to say until its own answer's first words come.
  const lookingNow = running?.kind === "look" && (latest?.suggestion_id ?? null) === running.before;
  // A look starting, and its answer's first words coming: the looked line is brought to the top of what scrolls (the
  // middle, or on the smallest card the panel as a whole), at once under reduced motion, so the answer comes into
  // sight. A chip's better answer stays where it is.
  const showing = lookingNow ? "look" : latest?.suggestion_id ?? null;
  const shownBefore = useRef(showing);
  useLayoutEffect(() => {
    const was = shownBefore.current;
    shownBefore.current = showing;
    if (was === showing || (showing !== "look" && was !== "look")) return;
    let frame = requestAnimationFrame(() => {
      frame = requestAnimationFrame(() => {
        if (middleEl.current) lookedToTop(middleEl.current);
      });
    });
    return () => cancelAnimationFrame(frame);
  }, [showing]);
  // The card takes the keyboard only while the Ask field is in use: a press on it asks for it; Esc, sending, leaving the
  // field (a press elsewhere, another app) or the field going gives it back.
  const keyboard = useRef(false);
  const onKeyboard = useRef(actions.onKeyboard);
  useEffect(() => {
    onKeyboard.current = actions.onKeyboard;
  });
  const takeKeyboard = useCallback((on: boolean) => {
    if (keyboard.current === on) return;
    keyboard.current = on;
    onKeyboard.current?.(on);
  }, []);
  const askField = useCallback((el: HTMLInputElement | null) => {
    if (!el) takeKeyboard(false);
  }, [takeKeyboard]);
  // A look started (its button, its keys or a chip) while Earlier answers is open: the list closes, so the look and its
  // answer show here. Opening the list while a look runs keeps it open.
  const busy = !!state.busy;
  const wasBusy = useRef(busy);
  useEffect(() => {
    if (busy && !wasBusy.current && folded) unfold();
    wasBusy.current = busy;
  }, [busy, folded, unfold]);

  if (ended) return <AfterCall answers={answers} actions={actions} />;
  if (sheet) return <section className="el-sh" aria-label={t("Screen help")}><ScreenHelpSheet onDone={actions.onSheetDone} /></section>;
  const plansCode = answers.error && (answers.error.code === "screen_help_not_in_plan" || answers.error.code === "tier_locked");
  const notInPlan = locked ?? (plansCode ? { plan: "" } : null);
  if (notInPlan) {
    return (
      <section className="el-sh" aria-label={t("Screen help")}>
        <p className="el-sh__upgrade">
          <span>{notInPlan.plan ? t("Screen help comes with :plan.", { plan: notInPlan.plan }) : t("Screen help isn't in your plan.")}</span>
          <PlansLink onPlans={actions.onPlans} />
        </p>
      </section>
    );
  }
  // Off for this call: nothing of it on the card (the card's ⋯ turns it on).
  if (!state.on) return null;

  const error = answers.error ? screenCode(answers.error.code, answers.error.message) : null;
  const hidden = state.supported === false || !!error?.hide;
  const hiddenLine = state.supported === false ? t("Screen help isn't available yet.") : error?.hide ? t(error.line) : null;
  const look = (e?: FormEvent) => {
    e?.preventDefault();
    asked.current = "look";
    actions.onLook(question);
    setQuestion("");
    // Sent: the keyboard goes back to the app in front.
    if (e) (e.currentTarget as HTMLFormElement).querySelector("input")?.blur();
    takeKeyboard(false);
  };
  const again = (kind: Again) => {
    if (!latest) return;
    asked.current = "again";
    actions.onAgain(kind, latest.suggestion_id);
  };
  const featureName = name ?? t("Call Assistant");
  const oneLine = t(ONE_LINE, { name: featureName });
  // The month's screen looks used up: said once, in the caption's colour (a limit, not an error); with a window picked
  // (a look would use one), See plans takes Look at screen's place. Questions without the screen still go.
  const usedUp = state.looks_left === 0 || answers.error?.code === "screen_help_limit";
  const plansInstead = usedUp && !!state.window;
  const limitLine = usedUp ? t(SCREEN_CODES.screen_help_limit.line) : null;
  const errorLine = error && !error.hide && answers.error?.code !== "screen_help_limit" ? t(error.line) : null;
  const shownLabel = plansInstead ? t("See plans") : state.busy ? t("Looking") : state.window ? t("Look at screen") : t("Ask");
  const rowShown = !hidden && state.permission;
  // The shortcut is shown once: beside the button, else in the line that asks for a look.
  const keysShown = rowShown && !!state.hotkey && !plansInstead;
  // One teal button on the card: Help me now, the card's own. Look at screen (or Ask) is plain beside it; only while a
  // look waits on a password seen is Don't send, the safe answer, teal.
  // Unconnected (or not in the plan) the folder is the foot; connected (or on a short card), it scrolls with the answer.
  const footFolder = !!folderLocked || !state.folder;
  const folder = (
    <Folder state={state} locked={folderLocked} planSaid={answers.error?.code === "folder_locked"} hits={hits} changes={changes} actions={actions}
      shown={latest && state.folder && state.appliable.includes(editsId(latest)) ? editsId(latest) : null} />
  );
  const moreShown = !folded && ((state.looks_left != null && !usedUp) || !!state.looked || lookingNow || !!latest || (folderShown && !footFolder));
  // A short card (its default 360 too): the look and its answer have the room, and Connect project folder (or its plan's
  // line) scrolls at their end instead of standing under them.
  const footInside = folderShown && footFolder && short && moreShown;
  return (
    <section className={`el-sh el-sh--call${folded ? " el-sh--folded" : ""}`} aria-label={t("Screen help")}>
      {/* What it does and asks stays whole at the top; the look and its answer (and a connected folder) scroll between it
          and the foot, Connect project folder; the card's own answer gives way first when they wouldn't fit. */}
      <div className="el-sh__controls">
        {rowShown && (
          <div className="el-sh__row">
            <Button size="sm" variant="secondary" className={`el-sh__look${state.nudge && !state.busy && !plansInstead ? " el-sh__look--nudge" : ""}`}
              loading={state.busy && !plansInstead} disabled={state.busy && !plansInstead} onClick={() => (plansInstead ? actions.onPlans() : look())}
              title={plansInstead ? undefined : oneLine}>
              {/* Every label it can show, in one place: it keeps the width of the widest, so it never moves under the pointer. */}
              <span className="el-sh__look-label">
                {[t("Look at screen"), t("Ask"), t("Looking"), t("See plans")].map((words) => (
                  <span key={words} aria-hidden={words === shownLabel ? undefined : true} data-shown={words === shownLabel || undefined}>{words}</span>
                ))}
              </span>
            </Button>
            {keysShown && <kbd className="el-sh__key-hint" dir="ltr">{state.hotkey}</kbd>}
            <span className="el-caption el-sh__looks">
              {state.window ? (
                <>
                  <bdi>{t("Looks at: :window", { window: windowWords(state.window, t) })}</bdi> · <Button size="sm" variant="quiet" className="el-sh__change" aria-haspopup="menu" aria-expanded={menu}
                    aria-label={t("Change what screen help looks at")} onClick={() => { if (!menu) actions.onOpenWindows(); setMenu(!menu); }}>{t("Change")}</Button>
                </>
              ) : (
                <Button size="sm" variant="quiet" className="el-sh__change" aria-haspopup="menu" aria-expanded={menu}
                  onClick={() => { if (!menu) actions.onOpenWindows(); setMenu(!menu); }}>{t("Pick a window")}</Button>
              )}
            </span>
          </div>
        )}
        {menu && (
          <div className="el-assist__menu el-sh__menu" role="menu" aria-label={t("Screen help")}>
            {windows === null ? <span className="el-caption">{t("Finding windows")}</span> : windows.map((w) => (
              <Button key={w.id} size="sm" variant="quiet" role="menuitem" onClick={() => { setMenu(false); actions.onPick(w.id); }}>
                <span dir="auto">{w.meeting ? t("Meeting window · :app", { app: w.app }) : `${w.app} · ${w.title}`}</span>
              </Button>
            ))}
            {state.system_picker && <Button size="sm" variant="quiet" role="menuitem" onClick={() => { setMenu(false); actions.onPickSystem(); }}>{t("Choose another window")}</Button>}
            <Button size="sm" variant="quiet" role="menuitem" onClick={() => { setMenu(false); actions.onTurnOff(); }}>{t("Turn off screen help")}</Button>
          </div>
        )}
        {hiddenLine && <p className="el-caption" role="status" dir={lineDir(hiddenLine)}>{hiddenLine}</p>}
        {!state.permission && (
          <p className="el-sh__upgrade" role="status">
            <span>{t("Allow screen capture for EchoLedger in System Settings.")}</span>
            <Button size="sm" variant="quiet" onClick={actions.onAllowCapture}>{t("Open System Settings")}</Button>
          </p>
        )}
        {!folded && state.nudge && !state.busy && !plansInstead && (
          <p className="el-caption" role="status">
            {state.hotkey && !keysShown ? t("They asked about the screen. Press Look at screen (:keys).", { keys: state.hotkey }) : t("They asked about the screen. Press Look at screen.")}
          </p>
        )}
        {/* The safe answer is the default: Don't send is the teal button, last as in every dialog, and the panel's focused
            button when the question comes (where a screen reader starts); the card itself never takes the keyboard for it
            (only its Ask field does, while in use). Send anyway is plain. */}
        {state.secret_pending && !state.busy && (
          <div className="el-assist__note el-sh__apply" role="alert">
            <span>{t(state.unread ? UNREAD_QUESTION : SECRET_QUESTION)}</span>
            <Button size="sm" variant="secondary" onClick={actions.onSendAnyway}>{t("Send anyway")}</Button>
            <Button size="sm" variant="primary" autoFocus onClick={actions.onDropLook}>{t("Don't send")}</Button>
          </div>
        )}
        {!folded && state.help_keys_taken && <p className="el-caption" role="status">{t(HELP_KEYS_TAKEN)}</p>}
        {!folded && state.notice && <p className="el-caption" role="status" dir={lineDir(state.notice)}>{t(state.notice)}</p>}
        {!folded && limitLine && (
          <p className="el-caption el-sh__upgrade" role="status" dir={lineDir(limitLine)}>
            <span>{limitLine}</span>
            {!plansInstead && <PlansLink onPlans={actions.onPlans} />}
          </p>
        )}
        {errorLine && (
          <p className="el-field__error el-sh__upgrade" role="alert" dir={lineDir(errorLine)}>
            <span>{errorLine}</span>
            {error?.plans && <PlansLink onPlans={actions.onPlans} />}
          </p>
        )}
        {!folded && !hidden && (
          <form className="el-input el-sh__ask" onSubmit={look}>
            <label htmlFor={questionId} className="el-visually-hidden">{state.window ? t("Ask about this window") : t("Ask for code, SQL or logic")}</label>
            <input id={questionId} ref={askField} dir={fieldDir(question, askHint)} value={question} onChange={(e) => setQuestion(e.target.value)}
              onPointerDown={() => takeKeyboard(true)} onFocus={() => takeKeyboard(true)} onBlur={() => takeKeyboard(false)}
              onKeyDown={(e) => {
                // Esc leaves the field and gives the keyboard back; it is the field's, never the card's ×.
                if (e.key !== "Escape") return;
                e.preventDefault();
                e.stopPropagation();
                e.currentTarget.blur();
                takeKeyboard(false);
              }}
              placeholder={askHint} />
          </form>
        )}
      </div>
      {moreShown && (
        <div className="el-sh__scroll" ref={middle}>
          {state.looks_left != null && !usedUp && <p className="el-caption" role="status">{tc(":count screen look left|:count screen looks left", state.looks_left)}</p>}
          <LookedLine state={state} actions={actions} />
          {lookingNow ? (
            <div aria-live="polite"><Say text={QUICK_LOOK} /></div>
          ) : (
            <>
              {latest && <AnswerView key={latest.suggestion_id} answer={latest} state={state} changes={changes} actions={actions} onAgain={again} working={running?.kind === "again"} chips={chips} />}
            </>
          )}
          {folderShown && (!footFolder || footInside) && folder}
        </div>
      )}
      {!folded && folderShown && footFolder && !footInside && folder}
    </section>
  );
}
