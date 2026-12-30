// Dialogs of the Projects page (since v1.5): naming a project or a subfolder, moving a project into another one (or to
// the top level), deleting one, moving recordings into a project or the Inbox, and the project picker they share.
import { useEffect, useId, useMemo, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { api, errorMessage, type ClientFolder } from "../../lib/ipc";
import { canMoveTo, projectLabel, projectTree, subtreeIds, visibleRows } from "../../lib/projects";
import { CloseIcon, FolderIcon, InboxIcon, PlusIcon, SearchIcon } from "../../components/Icons";
import { peopleNames } from "../../lib/placeNames";
import type { Notify } from "../../lib/notice";
import { wordsIn, type Lang } from "../../i18n";

/** Moves recordings into a project (null: the Inbox): one through its own change, several in one bulk action. */
export async function moveRecordings(ids: readonly string[], projectId: string | null): Promise<void> {
  if (ids.length === 1) await api.organiseSession(ids[0], { client_id: projectId });
  else await api.bulkSessions([...ids], "move", projectId);
}

/**
 * "Moved “Kick-off” to Acme › Invoices", "Moved 3 recordings to the Inbox": in `lang` (the window's language when left
 * out; a classic page passes "en"), the title and the project's name as they are. The new design has no place called
 * Inbox: there a recording is taken out of its project, as its Library says it.
 */
export function movedText(count: number, title: string | null | undefined, projects: readonly ClientFolder[], projectId: string | null, lang?: Lang): string {
  const { t, tc } = wordsIn(lang);
  const project = projectId ? projectLabel(projects, projectId) : "";
  if (!projectId && !lang) {
    if (count === 1) return title ? t("Took “:title” out of its project", { title }) : t("Took “the recording” out of its project");
    return tc("Took :count recordings out of their projects", count);
  }
  if (count === 1) {
    if (!projectId) return title ? t("Moved “:title” to the Inbox", { title }) : t("Moved “the recording” to the Inbox");
    if (title) return project ? t("Moved “:title” to :project", { title, project }) : t("Moved “:title” to the project", { title });
    return project ? t("Moved “the recording” to :project", { project }) : t("Moved “the recording” to the project");
  }
  if (!projectId) return tc("Moved :count recordings to the Inbox", count);
  return project ? tc("Moved :count recordings to :project", count, { project }) : tc("Moved :count recordings to the project", count);
}

/** A dialog sheet: Escape or a click beside it closes it, except while it is busy. */
export function Sheet({ title, onClose, busy = false, className = "", closeButton = false, children }: {
  title: string;
  onClose: () => void;
  busy?: boolean;
  className?: string;
  /** A × beside the title (a long sheet whose own buttons can be below the fold). */
  closeButton?: boolean;
  children: ReactNode;
}) {
  const titleId = useId();
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== "Escape" || busy || e.defaultPrevented) return;
      // Taken: the page below, which may hear the key after it, leaves it alone.
      e.preventDefault();
      onClose();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [busy, onClose]);
  // On the page itself, not inside the row or bar that opened it (a sticky bar would hold it under the rest).
  return createPortal(
    <div className="sheet-backdrop" onMouseDown={(e) => { if (e.target === e.currentTarget && !busy) onClose(); }}>
      <div className={`sheet card ${className}`.trim()} role="dialog" aria-modal="true" aria-labelledby={titleId}>
        {closeButton ? (
          <div className="sheet-head">
            <h2 id={titleId} className="sheet-title">{title}</h2>
            <button type="button" className="btn ghost icon-only" aria-label="Close" title="Close (Esc)" disabled={busy} onClick={onClose}><CloseIcon size={18} /></button>
          </div>
        ) : (
          <h2 id={titleId} className="sheet-title">{title}</h2>
        )}
        {children}
      </div>
    </div>,
    document.body,
  );
}

/** A new project, a new subfolder or a new name: `onSubmit` resolves to true once it is done (the caller closes it). */
export function NameDialog({ title, initial = "", submitLabel, hint, onSubmit, onClose }: {
  title: string;
  initial?: string;
  submitLabel: string;
  hint?: string;
  onSubmit: (name: string) => Promise<boolean>;
  onClose: () => void;
}) {
  const [name, setName] = useState(initial);
  const [busy, setBusy] = useState(false);
  const fieldId = useId();
  const text = name.trim();
  const submit = async () => {
    if (!text || busy || text === initial.trim()) return;
    setBusy(true);
    if (!(await onSubmit(text))) setBusy(false);
  };
  return (
    <Sheet title={title} onClose={onClose} busy={busy}>
      {hint && <p className="small muted">{hint}</p>}
      <form className="column" onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <label htmlFor={fieldId} className="small muted">Name</label>
        <input id={fieldId} className="input" autoFocus maxLength={120} value={name} dir="auto" onFocus={(e) => e.currentTarget.select()} onChange={(e) => setName(e.target.value)} />
        <div className="row sheet-actions">
          <span className="spacer" />
          <button type="button" className="btn ghost" disabled={busy} onClick={onClose}>Cancel</button>
          <button type="submit" className="btn primary" disabled={busy || !text || text === initial.trim()}>{submitLabel}</button>
        </div>
      </form>
    </Sheet>
  );
}

/**
 * The projects to pick from, indented by level, under one row for no project (`top`: the Inbox for recordings, the top
 * level for a project). `blocked` says why a row cannot be picked (null when it can). A search narrows a long list.
 */
export function ProjectPicker({ projects, top, value, onChange, blocked, label, lang = "en" }: {
  projects: readonly ClientFolder[];
  top: { label: string; inbox: boolean };
  /** The chosen row: a project's id, null for the top row, undefined while nothing is chosen. */
  value: string | null | undefined;
  onChange: (id: string | null) => void;
  blocked: (id: string | null) => string | null;
  label: string;
  /** Its own words' language: classic's English, the window's when the new design opens it (D-263). */
  lang?: Lang;
}) {
  const { t } = wordsIn(lang);
  const [query, setQuery] = useState("");
  const group = useId();
  const rows = useMemo(() => visibleRows(projectTree(projects), "all"), [projects]);
  const q = query.trim().toLowerCase();
  const shown = q ? rows.filter((r) => projectLabel(projects, r.project.id).toLowerCase().includes(q)) : rows;
  const row = (id: string | null, name: string, depth: number, icon: ReactNode) => {
    const reason = blocked(id);
    return (
      <label key={id ?? "top"} className={`pick-row ${reason ? "blocked" : ""} ${value === id ? "chosen" : ""}`} style={{ ["--depth" as string]: depth }} title={reason ?? undefined}>
        <input type="radio" name={group} checked={value === id} disabled={!!reason} onChange={() => onChange(id)} />
        {icon}
        <span className="pick-name" dir="auto">{name}</span>
        {reason && <span className="pick-note">{reason}</span>}
      </label>
    );
  };
  return (
    <div className="project-picker">
      {rows.length > 6 && (
        <label className="searchbox compact">
          <SearchIcon size={16} />
          <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t("Find a project")} aria-label={t("Find a project")} />
        </label>
      )}
      <div className="pick-list" role="radiogroup" aria-label={label}>
        {!q && row(null, top.label, 0, top.inbox ? <InboxIcon size={16} /> : <FolderIcon size={16} />)}
        {shown.map((r) => row(r.project.id, q ? projectLabel(projects, r.project.id) : r.project.name, q ? 0 : r.depth, <FolderIcon size={16} />))}
        {q && shown.length === 0 && <p className="small muted">{t("No project is called that.")}</p>}
      </div>
    </div>
  );
}

/** Why a project cannot move under a target (null when it can), in the words the picker shows (classic's English). */
export function moveBlock(projects: readonly ClientFolder[], project: ClientFolder, target: string | null, lang: Lang = "en"): string | null {
  const { t } = wordsIn(lang);
  if (target === (project.parent_id ?? null)) return t("It is here now");
  if (target === project.id) return t("This project");
  if (target !== null && subtreeIds(projects, project.id).has(target)) return t("One of its own folders");
  if (!canMoveTo(projects, project.id, target)) return t("Too deep: 4 levels at most");
  return null;
}

/** Moves a project into another one or to the top level. In English, or the window's language on the new path (`lang`). */
export function MoveProjectDialog({ project, projects, onMove, onClose, lang = "en" }: {
  project: ClientFolder;
  projects: readonly ClientFolder[];
  onMove: (parentId: string | null) => Promise<boolean>;
  onClose: () => void;
  lang?: Lang;
}) {
  const { t } = wordsIn(lang);
  const [target, setTarget] = useState<string | null | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  const move = async () => {
    if (target === undefined || busy) return;
    setBusy(true);
    if (!(await onMove(target))) setBusy(false);
  };
  return (
    <Sheet title={t("Move :name", { name: project.name })} onClose={onClose} busy={busy}>
      <p className="small muted">{t("Its recordings, files and folders move with it.")}</p>
      <ProjectPicker projects={projects} top={{ label: t("Top level"), inbox: false }} value={target} onChange={setTarget} label={t("Move to")}
        blocked={(id) => moveBlock(projects, project, id, lang)} lang={lang} />
      <div className="row sheet-actions">
        <span className="spacer" />
        <button type="button" className="btn ghost" disabled={busy} onClick={onClose}>{t("Cancel")}</button>
        <button type="button" className="btn primary" disabled={busy || target === undefined} onClick={() => void move()}>{t("Move")}</button>
      </div>
    </Sheet>
  );
}

/**
 * Moves recordings into a project or the Inbox (one from its row menu, several from the selection bar), or into a new
 * project made here.
 */
export function MoveRecordingsDialog({ ids, title = null, current, projects, notify, onClose, onMoved, onProjectCreated }: {
  ids: readonly string[];
  /** The recording's title when one is moved. */
  title?: string | null;
  /** The project they are all in now (null: the Inbox; undefined: not all the same). */
  current?: string | null;
  projects: readonly ClientFolder[];
  notify: Notify;
  onClose: () => void;
  onMoved?: (projectId: string | null) => void;
  onProjectCreated?: (project: ClientFolder) => void;
}) {
  const [target, setTarget] = useState<string | null | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  const [creating, setCreating] = useState(false);
  const [name, setName] = useState("");
  const nameId = useId();
  const count = ids.length;
  const move = async (projectId: string | null, list: readonly ClientFolder[] = projects) => {
    setBusy(true);
    try {
      await moveRecordings(ids, projectId);
      // The classic Library's dialog (LibraryView, LibraryOrganise): its notice in its English, in an Urdu window too.
      notify(movedText(count, title, list, projectId, "en"), false, projectId ? { kind: "project", id: projectId } : { kind: "library", folder: "inbox" });
      onMoved?.(projectId);
      onClose();
    } catch (e) {
      notify(errorMessage(e), true);
      setBusy(false);
    }
  };
  const createAndMove = async () => {
    const text = name.trim();
    if (!text || busy) return;
    setBusy(true);
    try {
      const { data } = await api.createClient(text);
      onProjectCreated?.(data);
      await move(data.id, [...projects, data]);
    } catch (e) {
      notify(errorMessage(e), true);
      setBusy(false);
    }
  };
  return (
    <Sheet title={count === 1 ? `Move “${title || "recording"}”` : `Move ${count} recordings`} onClose={onClose} busy={busy}>
      <ProjectPicker projects={projects} top={{ label: "Inbox", inbox: true }} value={target} onChange={setTarget} label="Move to"
        blocked={(id) => (current !== undefined && id === current ? (count === 1 ? "It is here now" : "They are here now") : null)} />
      {creating ? (
        <form className="row" onSubmit={(e) => { e.preventDefault(); void createAndMove(); }}>
          <label htmlFor={nameId} className="sr-only">New project name</label>
          <input id={nameId} className="input" placeholder="Project name" maxLength={120} autoFocus value={name} onChange={(e) => setName(e.target.value)} />
          <button type="submit" className="btn" disabled={busy || !name.trim()}>Create and move</button>
          <button type="button" className="btn ghost" disabled={busy} onClick={() => setCreating(false)}>Cancel</button>
        </form>
      ) : (
        <button type="button" className="btn text compact" style={{ justifySelf: "start" }} onClick={() => setCreating(true)}><PlusIcon size={14} />New project</button>
      )}
      <div className="row sheet-actions">
        <span className="spacer" />
        <button type="button" className="btn ghost" disabled={busy} onClick={onClose}>Cancel</button>
        <button type="button" className="btn primary" disabled={busy || target === undefined} onClick={() => target !== undefined && void move(target)}>Move</button>
      </div>
    </Sheet>
  );
}

/**
 * What a deleted project takes with it for good (the server's ProjectTree::delete): the new design's words, the parts by
 * the names the project's page gives them. Its recordings stay.
 */
export function projectLoss(): string {
  const { t } = wordsIn();
  const lost = peopleNames()
    ? t("Its documents, rules, agreements and everything remembered about it are deleted for good, and its share links stop working.")
    : t("Its files, brief, notes, memory and filing rules are deleted for good, and its share links stop working.");
  return `${lost} ${t("It can't be undone.")}`;
}

/** Deletes a project after saying what goes with it for good and what stays: the loss first in the new design. */
export function DeleteProjectDialog({ project, recordings, folders, parentName, onDelete, onClose, lang }: {
  project: ClientFolder;
  /** Recordings directly in it (they stay, in no project). */
  recordings: number;
  /** Its subfolders (they move up a level with their recordings). */
  folders: number;
  /** Where the subfolders go: the parent's name, null for the top level. */
  parentName: string | null;
  onDelete: () => Promise<boolean>;
  onClose: () => void;
  /** Classic's English; left out in the new design: the window's language (D-263), and no place called Inbox. */
  lang?: Lang;
}) {
  const { t, tc } = wordsIn(lang);
  const [busy, setBusy] = useState(false);
  const remove = async () => {
    setBusy(true);
    if (!(await onDelete())) setBusy(false);
  };
  const up = folders > 0 && <p>{parentName
    ? tc("Its folder moves up to :parent, with its recordings.|Its :count folders move up to :parent, with their recordings.", folders, { parent: parentName })
    : tc("Its folder moves up to the top level, with its recordings.|Its :count folders move up to the top level, with their recordings.", folders)}</p>;
  return (
    <Sheet title={t("Delete :name?", { name: project.name })} onClose={onClose} busy={busy}>
      {lang ? (
        <>
          <p>{recordings > 0
            ? tc("Its recording goes to the Inbox, so nothing is lost.|Its :count recordings go to the Inbox, so nothing is lost.", recordings)
            : t("Its recordings go to the Inbox, so nothing is lost.")}</p>
          {up}
          <p className="small muted">{t("Its files, brief, notes, memory and filing rules are deleted with it.")}</p>
        </>
      ) : (
        <>
          <p>{projectLoss()}</p>
          <p>{recordings > 0
            ? tc("Its recording stays in your Library, without a project.|Its :count recordings stay in your Library, without a project.", recordings)
            : t("Its recordings stay in your Library, without a project.")}</p>
          {up}
        </>
      )}
      <div className="row sheet-actions">
        <span className="spacer" />
        <button type="button" className="btn ghost" disabled={busy} onClick={onClose}>{t("Cancel")}</button>
        <button type="button" className="btn danger solid" disabled={busy} onClick={() => void remove()}>{busy ? t("Deleting…") : t("Delete project")}</button>
      </div>
    </Sheet>
  );
}
