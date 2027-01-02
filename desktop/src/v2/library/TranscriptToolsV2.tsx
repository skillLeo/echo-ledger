// The recording page's transcript tools in the new design (PLAN_V2_PARITY 4; classic's views/main/TranscriptTools.tsx
// and CallNotes.tsx): Find with every match marked and "N of M", Find and replace, Speakers, History with Restore
// original, a line edited in place, and the call notes of a recording filed under a project. Same commands as classic.
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from "react";
import {
  api, errorMessage, newerTranscript, type AnswerLanguage, type CallNotes, type NoteItem, type Segment, type TranscriptDetail, type TranscriptRevision, type TranscriptView,
} from "../../lib/ipc";
import { convertFailedText, convertingText } from "../../lib/progress";
import { formatWhen, timestamp } from "../../lib/format";
import { changedSpeakerNames, saidBy, speakerLabels } from "../../lib/player";
import { confirmAction } from "../../lib/confirm";
import { usePoll } from "../../lib/usePoll";
import { notesWorking } from "../../views/main/CallNotes";
import { Badge, Banner, Button, Checkbox, Dialog, EmptyState, Icon, Icons, Loading, SearchField, Segmented, Skeleton, TextField } from "../components";
import { sayProblem, type Say } from "./organise";
import { registerAction } from "../actions/registry";
import { replaceIn, undoOf } from "./replacePlan";
import { hasNewerText, sameWords, type UnsavedLine } from "./unsavedLines";
import { isAnswerLost } from "../../lib/connection";
import { lineDir, t, tc, useLanguage } from "../../i18n";

/**
 * Find in this transcript: the field, "N of M", previous and next; Enter, Shift+Enter and Esc as classic. While it has
 * matches it is the menu bar's Find next and Find previous too (⌘G and ⇧⌘G, F3 and Shift+F3 on Windows: windowsKeys.ts).
 */
export function FindBar({ query, onQuery, count, current, onStep, onClose }: {
  query: string;
  onQuery: (q: string) => void;
  count: number;
  current: number;
  onStep: (delta: 1 | -1) => void;
  onClose: () => void;
}) {
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    ref.current?.querySelector<HTMLInputElement>("input")?.focus();
    // Opened at the window's lower edge, the whole field comes into view, with the first lines under it.
    ref.current?.scrollIntoView?.({ block: "center" });
  }, []);
  const step = useRef(onStep);
  step.current = onStep;
  const matched = count > 0;
  useEffect(() => {
    if (!matched) return;
    const offs = [registerAction("edit.findNext", () => step.current(1)), registerAction("edit.findPrevious", () => step.current(-1))];
    return () => offs.forEach((off) => off());
  }, [matched]);
  const key = (e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === "Enter") {
      e.preventDefault();
      onStep(e.shiftKey ? -1 : 1);
    } else if (e.key === "Escape" && !query) {
      e.preventDefault();
      e.stopPropagation();
      onClose();
    }
  };
  return (
    <div className="el-findbar" role="search" aria-label={t("Find in this transcript")} ref={ref}>
      <SearchField label={t("Find in this transcript")} value={query} onChange={onQuery} onKeyDown={key} />
      <span className="el-findbar__count el-caption el-secondary" role="status">{query.trim() ? (count ? t(":current of :total", { current: current + 1, total: count }) : t("No matches")) : ""}</span>
      <Button size="sm" variant="quiet" icon={Icons.ChevronUpIcon} aria-label={t("Previous match")} disabled={!count} onClick={() => onStep(-1)} />
      <Button size="sm" variant="quiet" icon={Icons.ChevronDownIcon} aria-label={t("Next match")} disabled={!count} onClick={() => onStep(1)} />
      <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Close find")} onClick={onClose} />
    </div>
  );
}

/** A line's words weren't saved, and why. With no answer from the server nobody knows: then it doesn't claim it. */
export const notSavedText = (why: string): string => (!why ? t("The line wasn't saved.")
  : isAnswerLost(why) ? t("The line may not be saved: :error", { error: t(why) }) : t("The line wasn't saved: :error", { error: t(why) }));

/** Why words weren't saved, and what to do; a new one at every refusal, so a screen reader says it each time. */
function Refused({ id, text, saving, children }: { id?: string; text: string; saving: boolean; children?: ReactNode }) {
  return (
    <span className="el-line-editor__why el-caption el-row__error" lang={useLanguage()}>
      <Icon icon={Icons.ErrorIcon} size="sm" /><span key={saving ? "again" : "refused"} id={id} role={saving ? undefined : "alert"} dir={lineDir(text)}>{text}</span>
      {children}
    </span>
  );
}

/**
 * A line being edited: saves on leaving it or Ctrl/Cmd+Enter, Esc puts it back. It stays open until the server has the
 * words (`unsaved`: what was typed, on its way or not saved): when it can't be saved, the words, the reason and Try again
 * stand here, and the keyboard is where it was. Leaving it sends only what was typed since it was opened or refused;
 * without a word typed only Try again sends. A line that opens again by itself never takes the keyboard.
 */
export function LineEditor({ text, unsaved, onTyping, onSave, onCancel }: {
  /** The transcript's own words. */
  text: string;
  unsaved?: UnsavedLine;
  /** The line has the keyboard, or has it no more. */
  onTyping: (on: boolean) => void;
  /** The words, the line's text when typing began (it can have a newer one by now), and the unsaved ones they replace. */
  onSave: (text: string, base: string, was?: UnsavedLine) => void;
  /** The edit ends, and these unsaved words are given up with it. */
  onCancel: (was?: UnsavedLine) => void;
}) {
  const lang = useLanguage();
  const [typed, setTyped] = useState<{ words: string; base: string } | null>(null);
  const value = typed?.words ?? unsaved?.text ?? text;
  // What is typed takes the place of the unsaved words only when it was typed over the same text. The line can have gone
  // back to theirs meanwhile: then both are kept, and what was never sent doesn't wear the others' reason.
  const was = unsaved && (!typed || !hasNewerText(unsaved, typed.base)) ? unsaved : undefined;
  const saving = !!was?.saving;
  const why = was && was.why !== null ? notSavedText(was.why) : null;
  const latest = useRef({ typed, text, was, onTyping, onSave, onCancel });
  latest.current = { typed, text, was, onTyping, onSave, onCancel };
  /** The old words are wanted back. After a try whose answer got lost the server may have that one by now: they are sent too. */
  const giveBack = ({ text: own, was: refused, onSave: save, onCancel: cancel }: typeof latest.current) => (
    refused && refused.why !== null && isAnswerLost(refused.why) ? save(own, own, refused) : cancel(refused));
  /** What was typed goes out once; the old words typed back, or none at all, end the edit as Esc does. */
  const send = () => {
    const now = latest.current;
    if (!now.typed || now.was?.saving) return;
    const { words, base } = now.typed;
    now.typed = null;
    setTyped(null);
    if (words.trim() && !sameWords(words, base) && !sameWords(words, now.text)) now.onSave(words.trim(), base, now.was);
    else giveBack(now);
  };
  const leave = () => {
    if (typed) send();
    else if (!unsaved) onCancel();
  };
  const again = () => {
    if (typed) send();
    else if (was && !saving) onSave(was.text, was.base, was);
  };
  const putBack = () => {
    if (saving) return;
    latest.current.typed = null;
    setTyped(null);
    giveBack(latest.current);
  };
  // Leaving the page or the recording while a line is being edited saves it: an edit is never lost without a word. Words
  // that couldn't be saved are kept already: they wait, and aren't sent again unasked.
  useEffect(() => () => { latest.current.onTyping(false); send(); }, []); // eslint-disable-line react-hooks/exhaustive-deps
  // The words it was open for are saved, or wait under a newer text: with nothing typed since, the line closes.
  const openFor = useRef(unsaved);
  useLayoutEffect(() => {
    if (openFor.current && !unsaved && !typed) onCancel();
    openFor.current = unsaved;
  }, [unsaved]); // eslint-disable-line react-hooks/exhaustive-deps
  const how = saving ? t("Saving…")
    : !value.trim() ? t("A line can't be empty. Click outside it, or press Esc, and the old text is back.")
      : unsaved && !typed ? t("Esc puts the old text back.") : t("Click outside the line to save it. Esc puts it back.");
  const id = useId();
  return (
    // A press in here is not one on the line's words: it never plays them. The keys are the box's and Try again's.
    <span className="el-line-editing" onClick={(e) => e.stopPropagation()}
      onKeyDown={(e) => {
        if (e.key === "Enter" && (e.metaKey || e.ctrlKey)) { e.preventDefault(); leave(); }
        if (e.key === "Escape") { e.preventDefault(); e.stopPropagation(); putBack(); }
      }}>
      <textarea className="el-line-editor" aria-label={t("Edit line")} aria-describedby={why ? `${id}why ${id}how` : `${id}how`} value={value} dir="auto" rows={Math.min(6, Math.max(2, Math.ceil(value.length / 70)))}
        autoFocus={!why} readOnly={saving} onChange={(e) => setTyped({ words: e.target.value, base: typed?.base ?? text })}
        onFocus={() => onTyping(true)} onBlur={() => { onTyping(false); leave(); }} />
      {why && <Refused id={`${id}why`} text={why} saving={saving}><Button size="sm" loading={saving} onClick={again}>{t("Try again")}</Button></Refused>}
      <span id={`${id}how`} className="el-line-editor__how el-caption el-secondary" lang={lang} dir={lineDir(how)}>{how}</span>
    </span>
  );
}

/**
 * Words typed in a line that has a newer text by now (Find and replace, History, another device): the line shows that
 * text as every line does, and these wait under it. Only Try again puts them in its place; Discard drops them.
 */
export function WaitingWords({ line, heard, onSend, onDrop }: {
  line: UnsavedLine;
  /** The transcript's language: the face the words are drawn in. */
  heard?: string;
  onSend: () => void;
  onDrop: () => void;
}) {
  const lang = useLanguage();
  const id = useId();
  // Still on its way for the first time, or no answer came: nobody knows whether it is saved.
  const unsure = line.why === null || isAnswerLost(line.why);
  const newer = unsure ? t("This line has a newer text now. What you typed may not be saved:") : t("This line has a newer text now. What you typed wasn't saved:");
  return (
    <div className="el-line-waiting" role="group" aria-labelledby={id} lang={lang}>
      <span id={id} className="el-caption" dir={lineDir(newer)}>{newer}</span>
      <span className="el-line-waiting__words" dir="auto" lang={heard}>{line.text}</span>
      {line.why && <Refused text={t(line.why)} saving={line.saving} />}
      <span className="el-line-waiting__buttons">
        <Button size="sm" loading={line.saving} onClick={onSend}>{t("Try again")}</Button>
        <Button size="sm" variant="quiet" disabled={line.saving} onClick={onDrop}>{t("Discard")}</Button>
      </span>
    </div>
  );
}

/** One line kept free over a window's buttons, so they never move under the mouse: what stands there now, or what failed. */
function DialogLine({ error, children }: { error?: string | null; children?: string }) {
  return error
    ? <p className="el-dialog__line el-caption el-row__error" role="alert"><Icon icon={Icons.ErrorIcon} size="sm" /><span dir={lineDir(error)}>{error}</span></p>
    : <p className="el-dialog__line el-caption el-secondary" role="status">{children}</p>;
}

/** Nothing was changed in `transcriptId`: the recording has another version of its text by now, which came with the refusal. */
type OnNewer = (transcriptId: string, now: TranscriptDetail) => void;

/**
 * Find and replace: Match case, Whole words, Replace all. It says how many places change before it runs. Afterwards Undo
 * puts the words back; where that can't be exact (the new words were there before, the old ones are deleted) it asks first.
 */
export function ReplaceDialog({ transcriptId, segments, onReplaced, onNewer, onClose, say }: {
  transcriptId: string;
  /** The transcript's own words (what is replaced, whichever script is on screen). */
  segments: readonly Segment[];
  onReplaced: (t: TranscriptDetail) => void;
  onNewer: OnNewer;
  onClose: () => void;
  say: Say;
}) {
  const [find, setFind] = useState("");
  const [replace, setReplace] = useState("");
  const [matchCase, setMatchCase] = useState(false);
  const [whole, setWhole] = useState(false);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState<string | null>(null);
  const lines = useMemo(() => segments.map((s) => s.text ?? ""), [segments]);
  const plan = useMemo(() => {
    const ask = { find, replace, matchCase, wholeWord: whole };
    const { lines: after, count, places, kept } = replaceIn(lines, ask);
    return { ask, count, places, kept, sure: undoOf(lines, after, ask) !== null };
  }, [lines, find, replace, matchCase, whole]);
  // An empty second field deletes the words: its button says so, and has nothing to do where none are found.
  const deletes = !replace.trim() && plan.places > 0;
  // What was said about the last try goes when something else is asked for.
  useEffect(() => setNote(null), [find, replace, matchCase, whole]);
  const undo = async (back: NonNullable<ReturnType<typeof undoOf>>) => {
    try {
      const r = await api.replaceInTranscript(transcriptId, back.find, back.replace, back.matchCase, back.wholeWord);
      onReplaced(r.transcript);
      say(t("The words are back as they were"));
    } catch (e) {
      const now = newerTranscript(e);
      if (now) onNewer(transcriptId, now);
      sayProblem(say, errorMessage(e));
    }
  };
  const run = async () => {
    const { ask, count, kept, sure } = plan;
    // Every place found is a whole line: nothing can be deleted there.
    if (deletes && !count) return setNote(t("A line can't be empty. Type what should stand there instead."));
    const stay = kept ? `${tc(":count line is only these words and stays, because a line can't be empty.|:count lines are only these words and stay, because a line can't be empty.", kept)} ` : "";
    if (count > 0 && !sure && !(await confirmAction({
      title: deletes
        ? tc("Delete “:words” in :count place?|Delete “:words” in :count places?", count, { words: find.trim() })
        : tc("Replace “:words” in :count place?|Replace “:words” in :count places?", count, { words: find.trim() }),
      body: stay + t("There is no Undo for this. History can bring back only the original text, without your other corrections."),
      confirm: deletes ? t("Delete all") : t("Replace all"),
      tone: "danger",
    }))) return;
    setBusy(true);
    setNote(null);
    try {
      const r = await api.replaceInTranscript(transcriptId, find, replace, matchCase, whole);
      onReplaced(r.transcript);
      if (r.replaced === 0) setNote(t("Nothing matched."));
      else {
        const back = undoOf(lines, r.transcript.segments.map((s) => s.text ?? ""), ask);
        say(r.replaced === 1 ? t("Replaced 1 place") : t("Replaced :count places", { count: r.replaced }), back ? { label: t("Undo"), run: () => void undo(back) } : undefined);
        onClose();
      }
    } catch (e) {
      // What was typed stays here, for the version that the page shows then.
      const now = newerTranscript(e);
      if (now) onNewer(transcriptId, now);
      setNote(t(errorMessage(e)));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Dialog open title={t("Find and replace")} onClose={onClose}
      actions={<><Button onClick={onClose}>{t("Close")}</Button><Button variant={deletes ? "danger" : "primary"} disabled={!find.trim() || (!replace.trim() && !deletes)} loading={busy} loadingLabel={t("Replacing…")} onClick={() => void run()}>{deletes ? t("Delete all") : t("Replace all")}</Button></>}>
      <TextField label={t("Find")} value={find} onChange={(e) => setFind(e.target.value)} autoFocus />
      <TextField label={t("Replace with")} value={replace} onChange={(e) => setReplace(e.target.value)} />
      <Checkbox label={t("Match case")} checked={matchCase} onChange={(e) => setMatchCase(e.target.checked)} />
      <Checkbox label={t("Whole words")} checked={whole} onChange={(e) => setWhole(e.target.checked)} />
      <DialogLine error={note}>{!find.trim() ? "" : plan.places ? tc(":count place|:count places", plan.places) : t("No matches")}</DialogLine>
    </Dialog>
  );
}

/**
 * Rename the speakers; for a recording in a project, optionally remembered for that project too. The fields and
 * Save come once the names are read ([names] is null until then, [failed] when they could not be), so a save never takes
 * away a name that was not shown; it sends only what was changed here.
 */
export function SpeakersDialog({ sessionId, transcriptId, segments, heard, names, failed, onReload, hasProject, onSaved, onNewer, onClose, say }: {
  sessionId: string;
  /** The version whose voices get the names. */
  transcriptId: string;
  segments: readonly Segment[];
  /** The language its lines are in. */
  heard: string | undefined;
  names: Record<string, string> | null;
  failed: boolean;
  onReload: () => void;
  hasProject: boolean;
  onSaved: (transcriptId: string, names: Record<string, string>) => void;
  onNewer: OnNewer;
  onClose: () => void;
  say: Say;
}) {
  // Only what was typed here: every other field shows the name as it is now.
  const [typed, setTyped] = useState<Record<string, string>>({});
  const [remember, setRemember] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const labels = useMemo(() => speakerLabels([...segments]), [segments]);
  // How often the names were for a version that the recording doesn't show any more. "Speaker 1" can be the other person since:
  // what each voice says stands under its field, and the keyboard is there, so that no second Enter saves what nobody has read.
  const [refused, setRefused] = useState(0);
  const first = useRef<HTMLInputElement>(null);
  useEffect(() => { if (refused) first.current?.focus(); }, [refused]);
  const says = (label: string) => <span dir="auto" lang={heard}>{`“${saidBy(segments, label)}”`}</span>;
  const save = async () => {
    if (!names) return;
    const changed = changedSpeakerNames(labels, names, typed, remember);
    if (!Object.keys(changed).length) return onClose();
    setBusy(true);
    setError(null);
    try {
      const r = await api.renameSpeakers(sessionId, transcriptId, changed, remember);
      onSaved(transcriptId, r.speaker_names);
      say(t("Speakers renamed"));
      onClose();
    } catch (e) {
      // What was typed stays here, for the version that the page shows then.
      const now = newerTranscript(e);
      if (now) {
        onNewer(transcriptId, now);
        setRefused((n) => n + 1);
      }
      setError(now ? t(errorMessage(e)) : t("The names weren't saved: :error", { error: errorMessage(e) }));
      setBusy(false);
    }
  };
  return (
    <Dialog open title={t("Speakers")} description={error ? <span className="el-row__error" role="alert">{error}</span> : t("Names shown instead of the speaker labels, here and in what you copy or export.")} onClose={onClose}
      actions={<><Button onClick={onClose}>{t("Cancel")}</Button><Button variant="primary" disabled={!names} loading={busy} loadingLabel={t("Saving…")} onClick={() => void save()}>{t("Save")}</Button></>}>
      {!names && (failed
        ? <Banner tone="warning" icon={Icons.WarningIcon} action={<Button size="sm" onClick={onReload}>{t("Try again")}</Button>}>{t("Couldn't load the names.")}</Banner>
        : <Loading label={t("Loading the names")}>{labels.map((l) => <Skeleton key={l} shape="block" />)}</Loading>)}
      {names && labels.map((l, i) => (
        <TextField key={l} ref={i === 0 ? first : undefined} label={l} placeholder={l} value={typed[l] ?? names[l] ?? ""} maxLength={60} onChange={(e) => setTyped((d) => ({ ...d, [l]: e.target.value }))}
          hint={refused ? says(l) : undefined} />
      ))}
      {names && hasProject && <Checkbox label={t("Remember these names for this project")} checked={remember} onChange={(e) => setRemember(e.target.checked)} />}
    </Dialog>
  );
}

/** What made a revision, in the window's language (an unknown source as the server says it). */
function revisionWords(source: TranscriptRevision["source"]): string {
  switch (source) {
    case "original": return t("First version, as it was heard");
    case "edit": return t("Edited");
    case "replace": return t("Find and replace or vocabulary");
    case "restore": return t("Original restored");
    default: return source;
  }
}

/** The transcript's history; Restore original asks first: every correction goes, and there is no way back to it here. */
export function HistoryDialog({ transcriptId, edited, onRestored, onNewer, onClose, say }: {
  transcriptId: string;
  edited: boolean;
  onRestored: (t: TranscriptDetail) => void;
  onNewer: OnNewer;
  onClose: () => void;
  say: Say;
}) {
  const [revisions, setRevisions] = useState<TranscriptRevision[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let alive = true;
    api.transcriptRevisions(transcriptId).then((r) => alive && setRevisions(r.data)).catch((e) => alive && setError(errorMessage(e)));
    return () => {
      alive = false;
    };
  }, [transcriptId]);
  const restore = async () => {
    if (!(await confirmAction({ title: t("Put the original text back?"), body: t("All corrections in this transcript are removed, also those you made by hand."), confirm: t("Restore"), tone: "danger" }))) return;
    try {
      onRestored(await api.restoreTranscript(transcriptId));
      say(t("The original text is back"));
      onClose();
    } catch (e) {
      const now = newerTranscript(e);
      if (now) {
        onNewer(transcriptId, now);
        onClose(); // the changes listed here are another version's
      }
      sayProblem(say, errorMessage(e));
    }
  };
  return (
    <Dialog open title={t("History")} onClose={onClose} description={error ?? undefined}
      actions={<>{edited && <Button variant="danger" onClick={() => void restore()}>{t("Restore original")}</Button>}<Button onClick={onClose}>{t("Close")}</Button></>}>
      {revisions === null && !error ? <Loading label={t("Loading the history")}><Skeleton /></Loading>
        : revisions?.length === 0 ? <p className="el-secondary">{t("Not edited yet. Edits and corrections appear here, and the original can always be restored.")}</p>
          : (
            <ul className="el-history" aria-label={t("Changes")}>
              {revisions?.map((r) => (
                <li key={r.id}><span>{revisionWords(r.source)}</span><span className="el-caption el-secondary">{formatWhen(r.created_at)}{r.author ? ` · ${t("by :author", { author: r.author })}` : ""}</span></li>
              ))}
            </ul>
          )}
    </Dialog>
  );
}

/** What the call did to a thing, said in front of its line: a thing taken out must never read like a thing that is wanted. */
const changeWord = (kind: NonNullable<NoteItem["kind"]>): string =>
  kind === "add" ? t("notes_context.added") : kind === "remove" ? t("notes_context.removed") : t("notes_context.changed");

/** How long notes may be on their way before they can be ordered again: the server's own limit for writing them. */
export const NOTES_WAIT_MS = 10 * 60_000;
/** Since when, and when last, this window has seen each recording's notes on their way: leaving its page doesn't begin the
 * wait anew. */
const notesSince = new Map<string, { since: number; last: number }>();

/**
 * The call notes of a recording in a project: written on the server, in English or Roman Urdu; a line plays its moment.
 * The switch only chooses the language, the button beside it writes. The notes in sight stay until newer ones are there,
 * also when those could not be written: the server keeps the earlier lines with its answer. Notes that never come
 * (NOTES_WAIT_MS) don't hold the button: they can be ordered again, while the page goes on asking.
 */
export function CallNotesV2({ sessionId, onSeek, say }: { sessionId: string; onSeek: (ms: number) => void; say: Say }) {
  const [notes, setNotes] = useState<CallNotes | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  const [language, setLanguage] = useState<AnswerLanguage>("en");
  const [busy, setBusy] = useState(false);
  const [late, setLate] = useState(false);
  const [ordered, setOrdered] = useState(0);
  const load = async () => {
    try {
      const answer = await api.sessionNotes(sessionId);
      setNotes(answer?.data ?? null);
      setError(null);
    } catch (e) {
      setError(errorMessage(e));
    }
  };
  useEffect(() => {
    setNotes(undefined);
    void load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sessionId]);
  useEffect(() => {
    if (notes?.language === "roman_urdu" || notes?.language === "en") setLanguage(notes.language);
  }, [notes?.id, notes?.language]);
  const working = notesWorking(notes);
  usePoll(working, load);
  const known = notes !== undefined;
  useEffect(() => {
    if (!known) return;
    setLate(false);
    if (!working) {
      notesSince.delete(sessionId);
      return;
    }
    const now = Date.now();
    const kept = notesSince.get(sessionId);
    // Last seen longer ago than the whole wait: these are a later order's notes, and that one has its own 10 minutes.
    const since = kept && now - kept.last <= NOTES_WAIT_MS ? kept.since : now;
    notesSince.set(sessionId, { since, last: now });
    const timer = window.setTimeout(() => setLate(true), Math.max(0, since + NOTES_WAIT_MS - now));
    return () => {
      window.clearTimeout(timer);
      if (notesSince.has(sessionId)) notesSince.set(sessionId, { since, last: Date.now() });
    };
  }, [sessionId, known, working, ordered]);
  const waiting = working && !late;
  const write = async () => {
    if (busy || waiting) return;
    setBusy(true);
    try {
      setNotes((await api.writeSessionNotes(sessionId, language)).data);
      setError(null);
      // The wait is this order's own.
      notesSince.delete(sessionId);
      setOrdered((n) => n + 1);
    } catch (e) {
      sayProblem(say, errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  // Notes that are in sight stay there when asking for the newer ones fails; it is asked again.
  if (error && !notes) {
    return <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("The call notes didn't load")} body={error} action={<Button onClick={() => void load()}>{t("Try again")}</Button>} />;
  }
  if (notes === undefined) return <Loading label={t("Loading the call notes")}><Skeleton width="long" /><Skeleton width="medium" /></Loading>;
  const stopped = notes?.status === "failed" || notes?.status === "skipped";
  const lines = (notes?.sections ?? []).length > 0;
  return (
    <div className="el-notes">
      <div className="el-notes__bar">
        <Segmented label={t("Notes language")} value={language} onChange={setLanguage}
          options={[{ value: "en" as AnswerLanguage, label: t("English") }, { value: "roman_urdu" as AnswerLanguage, label: t("Roman Urdu") }]} />
        {(lines || notes?.status === "ready" || (working && late)) && (
          <Button loading={busy || waiting} onClick={() => void write()}>{language === "roman_urdu" ? t("Write again in Roman Urdu") : t("Write again in English")}</Button>
        )}
      </div>
      {working && (
        <p className="el-secondary" role="status">
          {error ? t("Couldn't check how far the notes are. EchoLedger keeps trying.")
            : late ? t("This is taking longer than usual. You can write them again.") : t("Writing the call notes… this takes a minute.")}
        </p>
      )}
      {stopped && lines && (
        <Banner tone="warning" icon={Icons.WarningIcon}>
          <strong>{t("The notes could not be written")}</strong>
          <span>{notes.error ? t(notes.error) : t("Try again in a moment.")}</span>
          <span>{t("The notes below are the earlier ones.")}</span>
        </Banner>
      )}
      {notes === null ? (
        <EmptyState icon={Icons.SparkleIcon} title={t("No notes for this call yet")} body={t("What was asked for, decided and still to confirm, from the transcript.")}
          action={<Button variant="primary" loading={busy} loadingLabel={t("Starting…")} onClick={() => void write()}>{t("Write call notes")}</Button>} />
      ) : stopped && !lines ? (
        <EmptyState tone="error" icon={Icons.WarningIcon} title={notes.status === "skipped" ? t("No notes were written for this call") : t("The notes could not be written")}
          body={notes.error ? t(notes.error) : t("Try again in a moment.")} action={<Button loading={busy} onClick={() => void write()}>{t("Try again")}</Button>} />
      ) : !lines ? (
        !working && <p className="el-secondary">{t("Nothing to note from this call.")}</p>
      ) : (
        notes.sections.map((section) => {
          // The server's headings (Asked for, Changes, Decisions…) in the window's language; one the app doesn't know stays.
          const heading = section.heading ? t(section.heading) : section.heading;
          return (
            <section key={section.key} className="el-group" aria-label={heading}>
              <h3 className="el-caption el-body-strong el-group__title">{heading}</h3>
              <ul className="el-notes__list">
                {section.items.map((item, i) => {
                  const at = item.at_ms ?? null;
                  const change = item.kind ? changeWord(item.kind) : null;
                  const said = (when: string) => (
                    <>
                      <span className="el-num el-caption el-secondary">{when}</span>
                      {change && <Badge tone={item.kind === "remove" ? "danger" : "neutral"}>{change}</Badge>}
                      <span dir="auto">{item.text}</span>
                      {item.verify && <Badge tone="warning">{t("Verify")}</Badge>}
                    </>
                  );
                  return (
                    <li key={i}>
                      {at !== null ? (
                        <button type="button" className="el-notes__line" onClick={() => onSeek(at)}
                          aria-label={t(":text · Play from :time", { text: change ? `${change}: ${item.text}` : item.text, time: timestamp(at) })}>{said(timestamp(at))}</button>
                      ) : (
                        // No moment to play from: words to read and to copy, not a button that does nothing.
                        <div className="el-notes__line el-notes__line--words" data-ptr="text">{said("")}</div>
                      )}
                    </li>
                  );
                })}
              </ul>
            </section>
          );
        })
      )}
    </div>
  );
}

/**
 * Beside the view switch while the default view is written: "Converting to Roman Urdu… 60%" (no percent until the first
 * lines are done); its ring is the steps' (Improving), once on the page. When it could not be written, "Couldn't convert
 * to Roman Urdu" and Try again.
 */
export function ConvertingLine({ view, percent = null, failed = false, retrying = false, onRetry }: {
  view: TranscriptView | null;
  percent?: number | null;
  failed?: boolean;
  retrying?: boolean;
  onRetry?: () => void;
}) {
  if (failed) {
    return (
      <span className="el-converting el-converting--failed" role="status" data-testid="convert-failed">
        <Icon icon={Icons.ErrorIcon} size="sm" />
        <span className="el-caption">{convertFailedText(view)}</span>
        {onRetry && <Button size="sm" variant="quiet" loading={retrying} loadingLabel={t("Starting…")} onClick={onRetry}>{t("Try again")}</Button>}
      </span>
    );
  }
  return (
    // No live region: a screen reader reads the percent at the ring when asked, and isn't told every one.
    <span className="el-converting" data-testid="converting-line"><span className="el-caption el-secondary">{convertingText(view, percent)}</span></span>
  );
}
