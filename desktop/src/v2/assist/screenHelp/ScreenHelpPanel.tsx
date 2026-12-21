// Screen help on the Call Assistant card (wireframe 7.7): "Screen help: VS Code" (a chip) with [Look at screen], then the
// answer in two views, Say (what to say, its ⟦key words⟧ tinted, its first words at once) and Code (monospace blocks
// with Copy, the file each belongs in and its note). A change to make is laid out as where it goes, the change (its
// files, the code, Apply to my project with Undo for the new files when a folder is connected) and what to say, whose
// last line is the honest time line. Off, it is one quiet chip; the
// first time it comes on, its one line says what it does. Without the plan, the plan's upgrade line, never a dead
// button. Drawn from props only (useScreenHelp feeds it), so the screenshots and the tests draw it as the card does.
import { useId, useState, type FormEvent } from "react";
import { lineDir, t, tc } from "../../../i18n";
import { LucideFolderInputIcon, LucideMonitorIcon } from "../../../components/Icons";
import { Button, Icons, Segmented } from "../../components";
import {
  CONFIRM_LINE, HELP_KEYS_TAKEN, SECRET_QUESTION, SWITCH_LINE, UNREAD_QUESTION, blockTitle, changeWords, keyWordParts, stripMarks,
  type Answers, type CodeBlock, type Edit, type FileHit, type Pickable, type ScreenAnswer, type ScreenHelpState,
} from "./screenHelp";
import "./screenHelp.css";

export type ScreenHelpActions = {
  /** The chip while off: on at once, or the first-time line first. */
  onTurnOn: () => void;
  onTurnOff: () => void;
  /** The first-time line answered: Turn on, or Not now. */
  onIntroDone: (turnOn: boolean) => void;
  /** The chip's menu opened: the windows are read again. */
  onOpenWindows: () => void;
  onPick: (id: number) => void;
  /** Choose another window: the system's picker (the list stays when there is none). */
  onPickSystem: () => void;
  onLook: (question: string) => void;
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
};

export type ScreenHelpPanelProps = {
  state: ScreenHelpState;
  answers: Answers;
  /** The plan has no screen help: the plan that brings it (its name). */
  locked: { plan: string } | null;
  /** The `ca_project_folder` flag is on. */
  folderShown: boolean;
  folderLocked: { plan: string } | null;
  /** The first-time line is showing (the chip was pressed while off, the first time). */
  intro: boolean;
  /** The windows of the chip's menu (null while read). */
  windows: Pickable[] | null;
  /** Why each answer's edits can't be applied now (null: they can; absent: not checked yet). */
  checks: Record<string, string | null>;
  hits: FileHit[] | null;
  /** The answer whose Apply waits for its second click (a file other tools can run). */
  confirming?: string | null;
  actions: ScreenHelpActions;
};

/** "VS Code" for the chip: the app's name, the meeting's own for the meeting window. */
function windowName(state: ScreenHelpState): string {
  const w = state.window;
  if (!w) return t("Pick a window");
  return w.kind === "meeting" ? t("Meeting window · :app", { app: w.app }) : w.app || w.title;
}

function Say({ text }: { text: string }) {
  return (
    <p className="el-sh__say" dir={lineDir(stripMarks(text))}>
      {keyWordParts(text).map((p, i) => (p.key ? <mark key={i} className="el-sh__key">{p.text}</mark> : <span key={i}>{p.text}</span>))}
    </p>
  );
}

function CodeBox({ block, onCopy }: { block: CodeBlock; onCopy: (text: string) => void }) {
  return (
    <figure className="el-sh__file">
      <figcaption className="el-sh__file-head">
        <span className="el-sh__file-name" dir="ltr">{blockTitle(block)}</span>
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => onCopy(block.code)}>{t("Copy")}</Button>
      </figcaption>
      {block.note && <p className="el-sh__note el-caption" dir="auto">{block.note}</p>}
      <pre className="el-sh__code" dir="ltr"><code data-language={block.language || undefined}>{block.code}</code></pre>
    </figure>
  );
}

/** Apply to my project for an answer's new files: only with a folder connected, Undo after. */
/** A change to a file that exists: shown with Copy only (never applied). */
function CopyOnlyEdit({ edit, onCopy }: { edit: Edit; onCopy: (text: string) => void }) {
  return (
    <figure className="el-sh__file">
      <figcaption className="el-sh__file-head">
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

/** Apply to my project: exactly the new files listed here (the core's own copy, with its hash), Undo after. */
function ApplyRow({ answer, state, checks, confirming, actions }: { answer: ScreenAnswer; state: ScreenHelpState; checks: Record<string, string | null>; confirming: string | null; actions: ScreenHelpActions }) {
  const id = answer.suggestion_id;
  const created = answer.plan.some((p) => p.change.trim().toLowerCase() === "new");
  if (!state.folder) return created ? <p className="el-caption">{t("Connect your project folder to add the new files.")}</p> : null;
  if (state.applied.includes(id)) {
    return (
      <div className="el-sh__apply" role="status">
        <span>{t("Applied to your project")}</span>
        <Button size="sm" variant="quiet" onClick={() => actions.onUndo(id)}>{t("Undo")}</Button>
      </div>
    );
  }
  const view = state.apply_files.find((v) => v.id === id);
  if (!view || view.files.length === 0) return null;
  const list = (
    <figure className="el-sh__file" aria-label={t("Apply adds these files")}>
      <figcaption className="el-sh__file-head"><span className="el-sh__file-name">{t("Apply adds these files")}</span></figcaption>
      {view.files.map((f) => (
        <div key={f.path}>
          <p className="el-sh__note el-caption" dir="ltr">{f.path} <bdi>{t("(new)")}</bdi></p>
          <pre className="el-sh__code el-sh__diff" dir="ltr"><span className="el-sh__line el-sh__line--added">{f.text}</span></pre>
        </div>
      ))}
    </figure>
  );
  if (confirming === id) {
    return (
      <>
        {list}
        <div className="el-assist__note el-sh__apply" role="alert">
          <span>{t(CONFIRM_LINE)}</span>
          <Button size="sm" variant="primary" onClick={() => actions.onApply(id, view.hash, true)}>{t("Apply anyway")}</Button>
        </div>
      </>
    );
  }
  const reason = checks[id];
  if (reason) return <>{list}<p className="el-caption" role="status" dir={lineDir(reason)}>{t(reason)}</p></>;
  return (
    <>
      {list}
      <div className="el-sh__apply">
        <Button size="sm" variant="primary" onClick={() => actions.onApply(id, view.hash)}>{t("Apply to my project")}</Button>
        <span className="el-caption">{t("Adds only the files above. Undo takes them back.")}</span>
      </div>
    </>
  );
}

function AnswerView({ answer, state, checks, confirming, actions }: { answer: ScreenAnswer; state: ScreenHelpState; checks: Record<string, string | null>; confirming: string | null; actions: ScreenHelpActions }) {
  const hasCode = answer.code.length > 0 || answer.plan.length > 0;
  const [view, setView] = useState<"say" | "code">("say");
  const shown = hasCode ? view : "say";
  const laidOut = !!answer.where || answer.plan.length > 0;
  const cut = answer.truncated && <p className="el-caption" role="note">{t("The code may be cut off: ask again for the rest")}</p>;
  return (
    <div className="el-sh__answer">
      <div className="el-sh__tabs">
        {hasCode && (
          <Segmented label={t("Answer")} value={shown} onChange={setView}
            options={[{ value: "say", label: t("Say") }, { value: "code", label: t("Code") }]} />
        )}
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} aria-label={t("Copy what to say")} title={t("Copy what to say")} disabled={answer.partial} onClick={() => actions.onCopy(stripMarks(answer.say))} />
      </div>
      {shown === "say" ? (
        <div aria-live="polite" aria-busy={answer.partial || undefined}>
          <Say text={answer.say} />
        </div>
      ) : laidOut ? (
        <ol className="el-sh__steps">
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
                {answer.plan.map((f) => <li key={f.file}><span dir="ltr">{f.file}</span> <span className="el-caption"><bdi dir="ltr">{changeWords(f.change, t)}</bdi></span></li>)}
              </ul>
            )}
            {answer.code.map((block, i) => <CodeBox key={i} block={block} onCopy={actions.onCopy} />)}
            {cut}
            {(answer.edits ?? []).filter((e) => e.find).map((e, i) => <CopyOnlyEdit key={`${e.path}-${i}`} edit={e} onCopy={actions.onCopy} />)}
            <ApplyRow answer={answer} state={state} checks={checks} confirming={confirming} actions={actions} />
          </li>
          <li>
            <h3 className="el-caption">{t("What to say")}</h3>
            <Say text={answer.say} />
          </li>
        </ol>
      ) : (
        <>
          {answer.code.map((block, i) => <CodeBox key={i} block={block} onCopy={actions.onCopy} />)}
          {cut}
        </>
      )}
    </div>
  );
}

function Folder({ state, locked, hits, actions }: { state: ScreenHelpState; locked: { plan: string } | null; hits: FileHit[] | null; actions: ScreenHelpActions }) {
  const [searching, setSearching] = useState(false);
  const [query, setQuery] = useState("");
  const id = useId();
  if (locked) {
    return (
      <p className="el-sh__upgrade">
        <span>{t("Connect project folder comes with :plan.", { plan: locked.plan })}</span>
        <Button size="sm" variant="quiet" onClick={actions.onPlans}>{t("See plans")}</Button>
      </p>
    );
  }
  if (!state.folder) {
    return (
      <div className="el-sh__row">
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
      {searching && (
        <>
          <div className="el-input el-search" role="search">
            <label htmlFor={id} className="el-visually-hidden">{t("Search files")}</label>
            <input id={id} dir="auto" value={query} placeholder={t("File name or code")}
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

export function ScreenHelpPanel({ state, answers, locked, folderShown, folderLocked, intro, windows, checks, hits, confirming = null, actions }: ScreenHelpPanelProps) {
  const [menu, setMenu] = useState(false);
  const [question, setQuestion] = useState("");
  const questionId = useId();
  const latest = answers.list[answers.list.length - 1] ?? null;
  const notInPlan = locked ?? (answers.error?.code === "screen_help_not_in_plan" ? { plan: "" } : null);

  if (notInPlan) {
    return (
      <section className="el-sh" aria-label={t("Screen help")}>
        <p className="el-sh__upgrade">
          <span>{notInPlan.plan ? t("Screen help comes with :plan.", { plan: notInPlan.plan }) : t("Screen help isn't in your plan.")}</span>
          <Button size="sm" variant="quiet" onClick={actions.onPlans}>{t("See plans")}</Button>
        </p>
      </section>
    );
  }

  if (!state.on) {
    return (
      <section className="el-sh" aria-label={t("Screen help")}>
        {state.supported === false ? (
          <p className="el-caption el-sh__row" role="status"><Button size="sm" variant="quiet" icon={LucideMonitorIcon} className="el-sh__chip" disabled>{t("Screen help: Off")}</Button>{t("Screen help isn't available yet.")}</p>
        ) : intro ? (
          <div className="el-assist__note el-sh__intro" role="note">
            <span>{t(SWITCH_LINE)}</span>
            <Button size="sm" variant="primary" onClick={() => actions.onIntroDone(true)}>{t("Turn on")}</Button>
            <Button size="sm" variant="quiet" onClick={() => actions.onIntroDone(false)}>{t("Not now")}</Button>
          </div>
        ) : (
          <div className="el-sh__row">
            <Button size="sm" variant="quiet" icon={LucideMonitorIcon} className="el-sh__chip" onClick={actions.onTurnOn}>{t("Screen help: Off")}</Button>
          </div>
        )}
      </section>
    );
  }

  const unavailable = state.supported === false || answers.error?.code === "screen_help_unavailable";
  const look = (e?: FormEvent) => {
    e?.preventDefault();
    actions.onLook(question);
    setQuestion("");
  };
  const errorLine = answers.error && answers.error.code !== "screen_help_unavailable" ? t(answers.error.message) : null;
  return (
    <section className="el-sh" aria-label={t("Screen help")}>
      <div className="el-sh__row">
        <span className="el-sh__badge"><span className="el-sh__dot" aria-hidden />{t("Screen help on")}</span>
        <Button size="sm" variant="quiet" icon={LucideMonitorIcon} iconEnd={Icons.ChevronDownIcon} className="el-sh__chip" aria-haspopup="menu" aria-expanded={menu}
          aria-label={t("Screen help: :window. Change the window or turn it off", { window: windowName(state) })}
          onClick={() => { if (!menu) actions.onOpenWindows(); setMenu(!menu); }}>
          <span dir="auto">{windowName(state)}</span>
        </Button>
        <span className="el-sh__spacer" />
        {!unavailable && state.permission && (
          <Button size="sm" variant="primary" loading={state.busy} loadingLabel={t("Looking")} disabled={state.busy} onClick={() => look()}
            title={state.hotkey ? `${state.window ? t("Look at screen") : t("Ask")} (${state.hotkey})` : undefined}>
            {state.window ? t("Look at screen") : t("Ask")}
          </Button>
        )}
        {state.hotkey && !unavailable && state.permission && <kbd className="el-sh__key-hint" dir="ltr">{state.hotkey}</kbd>}
      </div>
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
      {unavailable && <p className="el-caption" role="status">{t("Screen help isn't available yet.")}</p>}
      {!state.permission && (
        <p className="el-sh__upgrade" role="status">
          <span>{t("Allow screen capture for EchoLedger in System Settings.")}</span>
          <Button size="sm" variant="quiet" onClick={actions.onAllowCapture}>{t("Open System Settings")}</Button>
        </p>
      )}
      {state.busy && state.window && <p className="el-caption" role="status">{t("Looking at :window", { window: state.window.app || state.window.title })}</p>}
      {state.nudge && !state.busy && (
        <p className="el-caption" role="status">
          {state.hotkey ? t("They asked about the screen. Press Look at screen (:keys).", { keys: state.hotkey }) : t("They asked about the screen. Press Look at screen.")}
        </p>
      )}
      {state.secret_pending && !state.busy && (
        <div className="el-assist__note el-sh__apply" role="alert">
          <span>{t(state.unread ? UNREAD_QUESTION : SECRET_QUESTION)}</span>
          <Button size="sm" variant="primary" onClick={actions.onSendAnyway}>{t("Send anyway")}</Button>
          <Button size="sm" variant="quiet" onClick={actions.onDropLook}>{t("Don't send")}</Button>
        </div>
      )}
      {state.help_keys_taken && <p className="el-caption" role="status">{t(HELP_KEYS_TAKEN)}</p>}
      {state.notice && <p className="el-caption" role="status" dir={lineDir(state.notice)}>{t(state.notice)}</p>}
      {errorLine && <p className="el-field__error" role="alert" dir={lineDir(errorLine)}>{errorLine}</p>}
      {!unavailable && (
        <form className="el-input el-sh__ask" onSubmit={look}>
          <label htmlFor={questionId} className="el-visually-hidden">{state.window ? t("Ask about this window") : t("Ask for code, SQL or logic")}</label>
          <input id={questionId} dir="auto" value={question} onChange={(e) => setQuestion(e.target.value)}
            placeholder={state.window ? t("Ask about this window (optional)") : t("Ask for code, SQL or logic")} />
        </form>
      )}
      {state.looks_left != null && <p className="el-caption" role="status">{tc(":count screen look left|:count screen looks left", state.looks_left)}</p>}
      {latest && <AnswerView key={latest.suggestion_id} answer={latest} state={state} checks={checks} confirming={confirming} actions={actions} />}
      {folderShown && <Folder state={state} locked={folderLocked} hits={hits} actions={actions} />}
    </section>
  );
}
