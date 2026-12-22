// A change to the connected project folder on the screen help panel (V23-29): the relay's edits as the core reads them
// against the person's files now (screen_help_preview), shown as a diff before anything is written: each file, new or
// changed, its added and removed lines with their numbers and three kept lines around them. [Apply to my project]
// writes exactly what was shown (the diff's hash): a file saved since is never written over, and the diff is read again.
// After Apply, Undo in the same place puts each file back from its copy in the folder's .echoledger/undo. When the
// change can't be applied as the files are now, the reason and the edits with Copy only. Code never goes anywhere else:
// Copy, or Apply into the folder the person chose.
import { useCallback, useEffect, useId, useRef, useState } from "react";
import { api, errorMessage } from "../../../lib/ipc";
import { lineDir, t, tc } from "../../../i18n";
import { Button, Icons } from "../../components";
import { CONFIRM_LINE, type AppliedChange, type Edit } from "./screenHelp";
import "./projectChange.css";

/** One line of a file's change (project.rs DiffLine): kept, added or removed with its number, or kept lines left out. */
export type DiffLine = { kind: "same" | "added" | "removed"; line: number; text: string } | { kind: "gap"; lines: number };
/** What Apply would do to one file (project.rs FileChange): every line of the change, never cut. */
export type FileChange = { path: string; new: boolean; added: number; removed: number; lines: DiffLine[] };
/** The core's screen_help_preview: each file's change and the hash Apply names; or why it can't be applied now. */
export type ChangePreview = { hash: string; files: FileChange[]; reason: string | null };

/** The line under Apply. */
export const APPLY_LINE = "Writes only these files in :folder. Undo puts them back.";
/** The line in Apply's place while part of the change isn't shown: Apply writes only what was seen. */
export const SHOW_ALL_FIRST = "Show all of the change to apply it.";
/** A file's diff shows this many rows at first; the rest after its Show all. */
export const SHOWN_LINES = 400;

/** The scripts whose letters join, where a zero-width non-joiner or joiner between two of them is part of the word:
 * Arabic (Urdu, Persian), Syriac, N'Ko, Mongolian, and the Indic scripts (after a virama). Script extensions, so the
 * Arabic vowel marks count. */
const JOINING_SCRIPT = /[\p{scx=Arabic}\p{scx=Syriac}\p{scx=Nko}\p{scx=Mongolian}\p{scx=Devanagari}\p{scx=Bengali}\p{scx=Gurmukhi}\p{scx=Gujarati}\p{scx=Oriya}\p{scx=Tamil}\p{scx=Telugu}\p{scx=Kannada}\p{scx=Malayalam}\p{scx=Sinhala}]/u;
const LETTER = /\p{L}/u;
const MARK = /\p{M}/u;
const PICTOGRAPH = /\p{Extended_Pictographic}/u;
/** What may come between an emoji and the joiner of its sequence: the emoji presentation selector or a skin tone. */
const EMOJI_TAIL = /[\uFE0F\u{1F3FB}-\u{1F3FF}]/u;
const FORMAT = /\p{Cf}/u;
const ZWNJ = "\u200C";
const ZWJ = "\u200D";

/** Whether the joiner at `i` is part of what it sits in: between two letters of a joining script (the one before may be
 * its mark, a virama), or, a ZWJ, inside an emoji sequence (an emoji, maybe with its selector or skin tone, before it;
 * an emoji after it). */
function joinerInPlace(chars: string[], i: number): boolean {
  const [before, after] = [chars[i - 1], chars[i + 1]];
  if (!before || !after) return false;
  const joining = (c: string) => JOINING_SCRIPT.test(c);
  if (joining(before) && (LETTER.test(before) || MARK.test(before)) && joining(after) && LETTER.test(after)) return true;
  if (chars[i] !== ZWJ || !PICTOGRAPH.test(after)) return false;
  return PICTOGRAPH.test(before) || (EMOJI_TAIL.test(before) && i >= 2 && PICTOGRAPH.test(chars[i - 2]));
}

/**
 * Characters that change how text reads without being seen (bidi controls, zero-width spaces, tag characters and the
 * other format characters) made visible as their code ("⟨U+202E⟩"), so a change never hides what it writes. A
 * zero-width non-joiner or joiner (U+200C, U+200D) stays as it is only where the words need it: between two letters of
 * a joining script (Urdu, Persian, the Indic scripts) or inside an emoji sequence. Next to Latin letters, digits or
 * anything else, and anywhere in a file's path (`path`), it shows as its code too (pure).
 */
export function visible(text: string, { path = false }: { path?: boolean } = {}): string {
  if (!FORMAT.test(text)) return text;
  const chars = Array.from(text);
  const code = (c: string) => `⟨U+${c.codePointAt(0)!.toString(16).toUpperCase().padStart(4, "0")}⟩`;
  return chars.map((c, i) => {
    if (!FORMAT.test(c)) return c;
    const kept = !path && (c === ZWNJ || c === ZWJ) && joinerInPlace(chars, i);
    return kept ? c : code(c);
  }).join("");
}

export type ProjectChangeProps = {
  /** The id the answer's edits are kept by. */
  id: string;
  /** The connected folder's name. */
  folder: string;
  /** The relay's edits, shown with Copy when they can't be applied. */
  edits: Edit[];
  /** The diff (null while it is read; absent before). */
  preview: ChangePreview | null | undefined;
  applied: boolean;
  /** Apply waits for its second click (a file other tools can run on their own). */
  confirming: boolean;
  /** An Apply or Undo is running, this change's or another's: every Apply and Undo button says so and takes no click. */
  busy?: boolean;
  /** Why the last Apply or Undo didn't happen. */
  error: string | null;
  onApply: (hash: string, confirmed?: boolean) => void;
  onUndo: () => void;
  onCopy: (text: string) => void;
};

function Line({ line }: { line: DiffLine }) {
  if (line.kind === "gap") return <span className="el-pc__gap" dir="auto">{tc(":count unchanged line|:count unchanged lines", line.lines)}</span>;
  const sign = line.kind === "added" ? "+" : line.kind === "removed" ? "−" : " ";
  return (
    <span className={`el-pc__line el-pc__line--${line.kind}`}>
      <span className="el-pc__no" aria-hidden>{line.line}</span>
      <span className="el-pc__sign" aria-hidden>{sign}</span>
      {/* The sign in words for a screen reader (the + and − are drawn only); like the number and the sign, never copied
          with the code. */}
      {line.kind !== "same" && <span className="el-visually-hidden el-pc__said">{line.kind === "added" ? t("Line added") : t("Line removed")} </span>}
      <span className="el-pc__text">{visible(line.text)}</span>
    </span>
  );
}

/** The rows of a diff past [`SHOWN_LINES`] that its "more lines" row stands for: the lines it would show. */
const hiddenLines = (file: FileChange) => file.lines.slice(SHOWN_LINES).filter((l) => l.kind !== "gap").length;

/**
 * One file's change: its path, new or how many lines it adds and removes, and its lines; a long one its first
 * [`SHOWN_LINES`] rows, then how many more lines aren't shown, with Show all (never counted as unchanged).
 */
function FileDiff({ file, index, whole, onShowAll }: { file: FileChange; index: number; whole: boolean; onShowAll: () => void }) {
  const counts = file.new ? t("(new)") : `+${file.added} −${file.removed}`;
  const more = whole ? 0 : hiddenLines(file);
  const rows = more > 0 ? file.lines.slice(0, SHOWN_LINES) : file.lines;
  return (
    <figure className="el-sh__file el-pc__file" aria-label={t("Change to :file", { file: file.path })}>
      <figcaption className="el-sh__file-head" dir="ltr">
        <span className="el-sh__file-name" dir="ltr">{visible(file.path, { path: true })}</span>
        <bdi className={`el-pc__counts el-caption${file.new ? " el-pc__counts--words" : ""}`} dir={file.new ? undefined : "ltr"}>{counts}</bdi>
      </figcaption>
      {/* Focus comes here after Show all (the rows it brought are read from here). */}
      <pre className="el-sh__code el-pc__code" dir="ltr" tabIndex={-1} data-diff={index}>{rows.map((line, i) => <Line key={i} line={line} />)}</pre>
      {more > 0 && (
        <div className="el-pc__more" role="note">
          <span className="el-caption" dir="auto">{tc(":count more line not shown|:count more lines not shown", more)}</span>
          <Button size="sm" variant="quiet" onClick={onShowAll}>{t("Show all")}</Button>
        </div>
      )}
    </figure>
  );
}

/** An edit that can't be applied as the files are now: what it changes, with Copy. */
function CopyEdit({ edit, onCopy }: { edit: Edit; onCopy: (text: string) => void }) {
  return (
    <figure className="el-sh__file">
      <figcaption className="el-sh__file-head" dir="ltr">
        <span className="el-sh__file-name" dir="ltr">{visible(edit.path, { path: true })}</span>
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => onCopy(edit.replace)}>{t("Copy")}</Button>
      </figcaption>
      <pre className="el-sh__code el-sh__diff" dir="ltr">
        {edit.find && <span className="el-sh__line el-sh__line--removed">{visible(edit.find)}{"\n"}</span>}
        <span className="el-sh__line el-sh__line--added">{visible(edit.replace)}</span>
      </pre>
    </figure>
  );
}

export function ProjectChange({ id, folder, edits, preview, applied, confirming, busy = false, error, onApply, onUndo, onCopy }: ProjectChangeProps) {
  const lineId = useId();
  const undoLineId = useId();
  // The files whose whole change was asked for (Show all), each for the diff it was pressed on (`hash:path`): a diff
  // read again (a file saved since) is shown whole again before Apply. Apply waits until every file is shown whole.
  const [whole, setWhole] = useState<ReadonlySet<string>>(new Set());
  const shownWhole = (path: string) => whole.has(`${preview?.hash ?? ""}:${path}`);
  // After Show all, its button is gone: focus goes to that file's diff, or to Apply once nothing is left to show.
  const shownAll = useRef<number | null>(null);
  const changeRef = useRef<HTMLDivElement>(null);
  const applyRef = useRef<HTMLButtonElement>(null);
  const files = preview?.files ?? [];
  const unseen = files.some((f) => !shownWhole(f.path) && hiddenLines(f) > 0);
  useEffect(() => {
    const at = shownAll.current;
    if (at === null) return;
    shownAll.current = null;
    if (!unseen && applyRef.current) applyRef.current.focus();
    else changeRef.current?.querySelector<HTMLElement>(`[data-diff="${at}"]`)?.focus({ preventScroll: true });
  }, [whole, unseen]);
  // Applied: Undo, with the diff when it was read here (an applied change is never read again).
  if (!applied && !preview) {
    return <p className="el-caption" role="status">{t("Reading your files…")}</p>;
  }
  if (preview?.reason && !applied) {
    return (
      <div className="el-pc" data-change={id}>
        <p className="el-caption" role="status" dir={lineDir(t(preview.reason))}>{t(preview.reason)} {t("Copy the change into your editor instead.")}</p>
        {edits.map((edit, i) => <CopyEdit key={`${edit.path}-${i}`} edit={edit} onCopy={onCopy} />)}
      </div>
    );
  }
  return (
    <div className="el-pc" data-change={id} ref={changeRef}>
      {files.map((file, i) => (
        <FileDiff key={file.path} file={file} index={i} whole={shownWhole(file.path)} onShowAll={() => {
          shownAll.current = i;
          setWhole((w) => new Set(w).add(`${preview?.hash ?? ""}:${file.path}`));
        }} />
      ))}
      {error && <p className="el-field__error" role="alert" dir={lineDir(t(error))}>{t(error)}</p>}
      {/* Apply, Apply anyway and Undo take the same place, so nothing moves under the pointer. */}
      {applied ? (
        <div className="el-sh__apply" role="status">
          <Button size="sm" variant="quiet" icon={Icons.BackIcon} aria-describedby={undoLineId} loading={busy} onClick={onUndo}>{t("Undo")}</Button>
          <span id={undoLineId}>{t("Applied to your project")}</span>
        </div>
      ) : confirming ? (
        <div className="el-assist__note el-sh__apply" role="alert">
          <Button size="sm" variant="secondary" loading={busy} onClick={() => onApply(preview?.hash ?? "", true)}>{t("Apply anyway")}</Button>
          <span>{t(CONFIRM_LINE)}</span>
        </div>
      ) : (
        <div className="el-sh__apply">
          <Button ref={applyRef} size="sm" variant="secondary" aria-describedby={lineId} disabled={unseen} loading={busy} onClick={() => onApply(preview?.hash ?? "")}>{t("Apply to my project")}</Button>
          <span className="el-caption" id={lineId}>{unseen ? t(SHOW_ALL_FIRST) : t(APPLY_LINE, { folder })}</span>
        </div>
      )}
    </div>
  );
}

/**
 * The changes applied this call other than the one shown with its diff: each with the files it wrote and its Undo, until
 * it is undone or the call ends (a next look never takes it away).
 */
export function AppliedChanges({ changes, shown, busy, errors, onUndo }: { changes: AppliedChange[]; shown: string | null; busy: string | null; errors: Record<string, string | null>; onUndo: (id: string) => void }) {
  const lineId = useId();
  const rest = changes.filter((c) => c.id !== shown);
  if (rest.length === 0) return null;
  return (
    <ul className="el-pc__applied" aria-label={t("Applied changes")}>
      {rest.map((c, i) => (
        <li key={c.id}>
          <div className="el-sh__apply">
            {/* Every Undo says it waits while any Apply or Undo runs: one at a time. */}
            <Button size="sm" variant="quiet" icon={Icons.BackIcon} aria-describedby={`${lineId}-${i}`} loading={busy !== null} onClick={() => onUndo(c.id)}>{t("Undo")}</Button>
            <span className="el-caption" id={`${lineId}-${i}`}>
              {t("Applied to your project: :files", { files: c.files.join(", ") })}
            </span>
          </div>
          {errors[c.id] && <p className="el-field__error" role="alert" dir={lineDir(t(errors[c.id]!))}>{t(errors[c.id]!)}</p>}
        </li>
      ))}
    </ul>
  );
}

/** The connected folder's changes as the panel draws them: each answer's diff (null while read), why its Apply or Undo
 * didn't happen, the answer whose Apply waits for its second click, and the one whose Apply or Undo runs now. */
export type ProjectChanges = {
  previews: Record<string, ChangePreview | null>;
  errors: Record<string, string | null>;
  confirming: string | null;
  busy?: string | null;
};
export const NO_CHANGES: ProjectChanges = { previews: {}, errors: {}, confirming: null, busy: null };

/**
 * The changes of the newest answer with edits (`id`, while a folder is connected): its diff read from the core when it
 * comes, again after Undo, and again when Apply is refused (a file saved since: the new diff is shown, never written
 * over); Apply and Undo, one at a time (a second press while one runs does nothing).
 */
export function useProjectChanges(id: string | null, folder: boolean, applied: boolean) {
  const [previews, setPreviews] = useState<Record<string, ChangePreview | null>>({});
  const [errors, setErrors] = useState<Record<string, string | null>>({});
  const [confirming, setConfirming] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const running = useRef(false);
  const read = useCallback((answer: string) => {
    setPreviews((p) => ({ ...p, [answer]: p[answer] ?? null }));
    (api.screenHelpPreview(answer) as Promise<ChangePreview>).then(
      (preview) => setPreviews((p) => ({ ...p, [answer]: preview })),
      (e) => setPreviews((p) => ({ ...p, [answer]: { hash: "", files: [], reason: errorMessage(e) } })),
    );
  }, []);
  useEffect(() => {
    if (id && folder && !applied) read(id);
  }, [id, folder, applied, read]);
  const once = (answer: string, run: () => Promise<unknown>) => {
    if (running.current) return;
    running.current = true;
    setBusy(answer);
    setErrors((e) => ({ ...e, [answer]: null }));
    void run().finally(() => {
      running.current = false;
      setBusy(null);
    });
  };
  const apply = (answer: string, hash: string, confirmed = false) => {
    // While one runs, a press changes nothing: not even the second click it waits for.
    if (running.current) return;
    setConfirming(null);
    once(answer, () => api.screenHelpApply(answer, hash, confirmed).catch((e) => {
      const said = errorMessage(e);
      // A file other tools can run on their own: the warning and Apply anyway, never written on the first click.
      if (said === CONFIRM_LINE) return setConfirming(answer);
      setErrors((x) => ({ ...x, [answer]: said }));
      read(answer);
    }));
  };
  const undo = (answer: string) => {
    once(answer, () => api.screenHelpUndo(answer).catch((e) => setErrors((x) => ({ ...x, [answer]: errorMessage(e) }))));
  };
  return { previews, errors, confirming, busy, apply, undo };
}
