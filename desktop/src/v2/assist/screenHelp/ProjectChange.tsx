// A change to the connected project folder on the screen help panel (V23-29): the relay's edits as the core reads them
// against the person's files now (screen_help_preview), shown as a diff before anything is written: each file, new or
// changed, its added and removed lines with their numbers and three kept lines around them. [Apply to my project]
// writes exactly what was shown (the diff's hash): a file saved since is never written over, and the diff is read again.
// After Apply, Undo in the same place puts each file back from its copy in the folder's .echoledger/undo. When the
// change can't be applied as the files are now, the reason and the edits with Copy only. Code never goes anywhere else:
// Copy, or Apply into the folder the person chose.
import { useCallback, useEffect, useId, useState } from "react";
import { api, errorMessage } from "../../../lib/ipc";
import { lineDir, t, tc } from "../../../i18n";
import { Button, Icons } from "../../components";
import { CONFIRM_LINE, type Edit } from "./screenHelp";
import "./projectChange.css";

/** One line of a file's change (project.rs DiffLine): kept, added or removed with its number, or kept lines left out. */
export type DiffLine = { kind: "same" | "added" | "removed"; line: number; text: string } | { kind: "gap"; lines: number };
/** What Apply would do to one file (project.rs FileChange). */
export type FileChange = { path: string; new: boolean; added: number; removed: number; lines: DiffLine[] };
/** The core's screen_help_preview: each file's change and the hash Apply names; or why it can't be applied now. */
export type ChangePreview = { hash: string; files: FileChange[]; reason: string | null };

/** The line under Apply. */
export const APPLY_LINE = "Writes only these files in :folder. Undo puts them back.";

export type ProjectChangeProps = {
  /** The answer's id. */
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
      <span className="el-pc__text">{line.text}</span>
    </span>
  );
}

/** One file's change: its path, new or how many lines it adds and removes, and its lines. */
function FileDiff({ file }: { file: FileChange }) {
  const counts = file.new ? t("(new)") : `+${file.added} −${file.removed}`;
  return (
    <figure className="el-sh__file el-pc__file" aria-label={t("Change to :file", { file: file.path })}>
      <figcaption className="el-sh__file-head">
        <span className="el-sh__file-name" dir="ltr">{file.path}</span>
        <bdi className={`el-pc__counts el-caption${file.new ? " el-pc__counts--words" : ""}`} dir={file.new ? undefined : "ltr"}>{counts}</bdi>
      </figcaption>
      <pre className="el-sh__code el-pc__code" dir="ltr">{file.lines.map((line, i) => <Line key={i} line={line} />)}</pre>
    </figure>
  );
}

/** An edit that can't be applied as the files are now: what it changes, with Copy. */
function CopyEdit({ edit, onCopy }: { edit: Edit; onCopy: (text: string) => void }) {
  return (
    <figure className="el-sh__file">
      <figcaption className="el-sh__file-head">
        <span className="el-sh__file-name" dir="ltr">{edit.path}</span>
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => onCopy(edit.replace)}>{t("Copy")}</Button>
      </figcaption>
      <pre className="el-sh__code el-sh__diff" dir="ltr">
        {edit.find && <span className="el-sh__line el-sh__line--removed">{edit.find}{"\n"}</span>}
        <span className="el-sh__line el-sh__line--added">{edit.replace}</span>
      </pre>
    </figure>
  );
}

export function ProjectChange({ id, folder, edits, preview, applied, confirming, error, onApply, onUndo, onCopy }: ProjectChangeProps) {
  const lineId = useId();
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
    <div className="el-pc" data-change={id}>
      {preview?.files.map((file) => <FileDiff key={file.path} file={file} />)}
      {error && <p className="el-field__error" role="alert" dir={lineDir(t(error))}>{t(error)}</p>}
      {/* Apply, Apply anyway and Undo take the same place, so nothing moves under the pointer. */}
      {applied ? (
        <div className="el-sh__apply" role="status">
          <Button size="sm" variant="quiet" icon={Icons.BackIcon} onClick={onUndo}>{t("Undo")}</Button>
          <span>{t("Applied to your project")}</span>
        </div>
      ) : confirming ? (
        <div className="el-assist__note el-sh__apply" role="alert">
          <Button size="sm" variant="primary" onClick={() => onApply(preview?.hash ?? "", true)}>{t("Apply anyway")}</Button>
          <span>{t(CONFIRM_LINE)}</span>
        </div>
      ) : (
        <div className="el-sh__apply">
          <Button size="sm" variant="primary" aria-describedby={lineId} onClick={() => onApply(preview?.hash ?? "")}>{t("Apply to my project")}</Button>
          <span className="el-caption" id={lineId}>{t(APPLY_LINE, { folder })}</span>
        </div>
      )}
    </div>
  );
}

/**
 * The changes of the newest answer with edits (`id`, while a folder is connected): its diff read from the core when it
 * comes, again after Undo, and again when Apply is refused (a file saved since: the new diff is shown, never written
 * over); Apply and Undo.
 */
/** The connected folder's changes as the panel draws them: each answer's diff (null while read), why its Apply or Undo
 * didn't happen, and the answer whose Apply waits for its second click. */
export type ProjectChanges = {
  previews: Record<string, ChangePreview | null>;
  errors: Record<string, string | null>;
  confirming: string | null;
};
export const NO_CHANGES: ProjectChanges = { previews: {}, errors: {}, confirming: null };

export function useProjectChanges(id: string | null, folder: boolean, applied: boolean) {
  const [previews, setPreviews] = useState<Record<string, ChangePreview | null>>({});
  const [errors, setErrors] = useState<Record<string, string | null>>({});
  const [confirming, setConfirming] = useState<string | null>(null);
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
  const apply = (answer: string, hash: string, confirmed = false) => {
    setConfirming(null);
    setErrors((e) => ({ ...e, [answer]: null }));
    api.screenHelpApply(answer, hash, confirmed).catch((e) => {
      const said = errorMessage(e);
      // A file other tools can run on their own: the warning and Apply anyway, never written on the first click.
      if (said === CONFIRM_LINE) return setConfirming(answer);
      setErrors((x) => ({ ...x, [answer]: said }));
      read(answer);
    });
  };
  const undo = (answer: string) => {
    setErrors((e) => ({ ...e, [answer]: null }));
    api.screenHelpUndo(answer).catch((e) => setErrors((x) => ({ ...x, [answer]: errorMessage(e) })));
  };
  return { previews, errors, confirming, apply, undo };
}
