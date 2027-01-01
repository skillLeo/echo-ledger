// Labels in the v2 Library (D14, contract 2.0.0-m; PLAN_LIBRARY_FILTERS: "lists ARE labels"). A label is one of the
// person's lists kept by the server (a name, a colour, a place in the order), so the same labels in the same order show
// on every device. They live in the sidebar's LABELS section (LabelsNav): choosing one shows its recordings, "+ New
// label" makes one, and each has Show recordings, Rename…, Colour ›, Move up / Move down and Delete label…. A recording's ⋮ and
// right-click have Labels ▸ to put it in or take it out of them. Every word is in the window's language (desktop Urdu,
// D1b), the shared list dialogs' too (given their words here); a label's name is the person's own.
import { useCallback, useMemo, useRef, useState, useSyncExternalStore } from "react";
import { listen } from "@tauri-apps/api/event";
import { api, errorMessage, type LibraryItem, type ListItem } from "../../lib/ipc";
import {
  Button, ContextMenu, Dialog, Icon, Icons, LABEL_COLOURS, LabelDot, LabelMark, NewListDialog, RenameListDialog,
  addToListItems, deleteListWords, labelColourName, menuPointFor, type LabelColour, type NewListWords, type RenameListWords,
} from "../components";
import type { MenuItem } from "../components/Menu";
import { contextItems, LABEL, LABEL_V2 } from "../actions/contextMenus";
import { beginReorder, dragJustEnded, REORDER_ATTRIBUTE } from "../../lib/dragMove";
import { LabelEditor, type LabelFields } from "../labels/LabelEditor";
import { rememberIcon } from "../labels/labelIcons";
import { deleteLabel, deleteQuestion, restoreLabel, saveLabel } from "../labels/labelActions";
import { currentPlatform, popupNative } from "../actions/popup";
import { choiceItems, type ActionContext } from "../actions/registry";
import { useActions } from "../actions/useActions";
import { panelChosen } from "../shell/NavRail";
import { sayProblem, type Say } from "./organise";
import { libraryTabName, libraryViewName } from "./facets";
import { lineDir, t, useLanguage, type Lang } from "../../i18n";

/** What a label's menu runs (contextMenus LABEL's ids). */
const LABEL_IDS = ["label.showRecordings", "file.rename", "label.edit", "label.colour", "view.moveUp", "view.moveDown", "label.delete"] as const;

/** A label's key: its name in lower case, as the server keys it. */
export const listKey = (name: string) => name.toLowerCase();

/** The eight colours' names, in the window's language (the picker's, and a label's Colour ›). */
const colourNames = (): Record<LabelColour, string> => ({
  grey: t("Grey"), red: t("Red"), orange: t("Orange"), amber: t("Amber"), green: t("Green"), teal: t("Teal"), blue: t("Blue"), pink: t("Pink"),
});

/** The words of labels (the components' list words, as the Library says them now), in the window's language. */
export function labelWords() {
  const taken = (name: string) => t("You already have a label called :name.", { name });
  const dialog = { name: t("Label name"), cancel: t("Cancel"), close: t("Close"), duplicate: taken };
  const newDialog: NewListWords = { ...dialog, title: t("New label"), colour: t("Colour"), create: t("Create"), colourNames: colourNames() };
  const renameDialog: RenameListWords = { ...dialog, title: t("Rename label"), save: t("Save") };
  return { section: t("Labels"), add: t("New label"), menu: t("Labels"), newDialog, renameDialog, newItem: t("New label…") };
}

/**
 * The library views' names are reserved: a label can't be called All, All recordings, Unread or Important, in English
 * (as the server keys them) or in the window's language.
 */
export function reservedNames(): string[] {
  const names = (lang?: Lang) => [libraryTabName("all", lang), libraryViewName("all", lang), libraryViewName("unread", lang), libraryViewName("important", lang)];
  return [...new Set([...names("en"), ...names()])];
}

// The person's labels, one copy for the window (the sidebar and the Library show the same): read from the server when
// first needed, again whenever the library changes; forgotten when nothing shows them any more.
let lists: ListItem[] | null = null;
const listeners = new Set<() => void>();
let unlisten: (() => void) | null = null;
/** Counts how often nothing showed them any more: what was asked for before is not what is shown now (another sign-in). */
let forgotten = 0;
const emit = () => listeners.forEach((l) => l());
const setShared = (next: ListItem[] | null) => {
  lists = next;
  emit();
};
async function reloadShared() {
  const asked = forgotten;
  try {
    const read = (await api.lists()) ?? null;
    if (asked === forgotten) setShared(read);
  } catch {
    // Labels are an extra: the Library works without them.
  }
}
function subscribe(listener: () => void) {
  if (listeners.size === 0) {
    lists = null;
    void reloadShared();
    const un = listen("library:updated", () => void reloadShared());
    unlisten = () => void un.then((f) => f());
  }
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
    if (listeners.size === 0) {
      unlisten?.();
      unlisten = null;
      lists = null;
      forgotten++;
    }
  };
}
const snapshot = () => lists;

/** The person's labels (null on a server without them), the same for every part of the window. */
export function useLists() {
  const now = useSyncExternalStore(subscribe, snapshot, snapshot);
  const setLists = useCallback((next: ListItem[]) => setShared(next), []);
  const reload = useCallback(() => reloadShared(), []);
  return { lists: now, setLists, reload };
}

const noSubscribe = () => () => undefined;
const noLists = () => null;

/**
 * The person's labels by key, for rows' chips with labels_v2; without it nothing, and nothing is asked of the server
 * (a row's colours are then the recording's own).
 */
export function useLabelsByKey(on: boolean): ReadonlyMap<string, ListItem> | null {
  const now = useSyncExternalStore(on ? subscribe : noSubscribe, on ? snapshot : noLists, on ? snapshot : noLists);
  return useMemo(() => (now ? new Map(now.map((l) => [l.key, l])) : null), [now]);
}

/**
 * A row's labels as the Library draws them: each one's colour from the person's labels, else the recording's own, and
 * with labels_v2 its icon for the chip. The Library, a project's Overview and its Recordings tab all draw them this way.
 */
export function rowLabels(item: LibraryItem, byKey: ReadonlyMap<string, ListItem> | null, labelsV2: boolean) {
  return (item.labels ?? []).map((name) => {
    const key = listKey(name);
    const list = byKey?.get(key);
    return { name, key, colour: list?.color ?? item.label_colors?.[name] ?? null, icon: labelsV2 ? list?.icon ?? null : undefined };
  });
}

/**
 * Labels ▸ for the chosen recordings, as a sub-menu: each label ticked when every chosen recording has it, New label…
 * at the end.
 */
export function addToListMenu({ lists: all, chosen, onToggle, onNew }: {
  lists: readonly ListItem[];
  chosen: readonly LibraryItem[];
  onToggle: (list: ListItem, on: boolean) => void;
  onNew: () => void;
}): MenuItem {
  const inAll = (key: string) => chosen.length > 0 && chosen.every((i) => (i.labels ?? []).some((l) => listKey(l) === key));
  const checked = new Set(all.filter((l) => inAll(l.key)).map((l) => l.name));
  const words = labelWords();
  return {
    label: words.menu, icon: Icons.LabelIcon, group: t("Organise"),
    items: addToListItems({
      lists: all.map((l) => ({ name: l.name, colour: l.color })), checked, onNew, words: { newList: words.newItem },
      onToggle: (name) => {
        const list = all.find((l) => l.name === name);
        if (list) onToggle(list, !checked.has(name));
      },
    }),
  };
}

type Editing = { kind: "rename" | "delete" | "edit"; list: ListItem };

/** Under the name field: a library view's name is reserved, another label's name is in use. */
const nameWords = (taken: (name: string) => string, reserved: readonly string[]) => ({
  duplicate: (name: string) => (reserved.includes(name) ? t(":name is one of the Library's views. Choose another name.", { name }) : taken(name)),
});

/**
 * The sidebar's LABELS section: a header that folds (kept on this computer) with "+" (shown on hover and on keyboard
 * focus), each label with its colour dot and its count (muted), the one shown marked, its menu on ⋮ or a right-click,
 * and "+ New label" as a row only while there are none. The
 * dialogs it opens: New label, Rename label and the Delete question (Colour › sets a colour at once).
 */
export function LabelsNav({ counts, current, onOpen, onGone, say, onLibraryChanged, labelsV2 = false }: {
  /** How many recordings have each label, by key. */
  counts: Readonly<Record<string, number>>;
  /** The label shown in the Library (its key), if one is. */
  current: string | null;
  onOpen: (key: string) => void;
  /** The label shown was deleted or renamed away: the Library goes back to All. */
  onGone: () => void;
  say: Say;
  /** The recordings' labels changed (a rename, a recolour or a delete): the Library is synced once. */
  onLibraryChanged: () => void;
  /**
   * Labels v2 (LABELS.md 2–4, contract 2.0.0-ce): each label's icon (or dot) in its colour; its menu has Edit label…
   * (the editor: name, colour, icon) in place of Rename… and Colour ›; dragging one moves it; "+ New label" opens the
   * editor; Delete says how many recordings it is on, and Undo brings it back for a minute.
   */
  labelsV2?: boolean;
}) {
  const { lists: all, setLists, reload } = useLists();
  // Drawn again in the new language when it changes.
  useLanguage();
  const [folded, setFolded] = useState(() => {
    try {
      return window.localStorage.getItem("echoledger-sidebar-labels-folded") === "1";
    } catch {
      return false;
    }
  });
  const [creating, setCreating] = useState(false);
  const [menu, setMenu] = useState<{ list: ListItem; at: { x: number; y: number } } | null>(null);
  const [editing, setEditing] = useState<Editing | null>(null);
  const [busy, setBusy] = useState(false);
  // labels_v2: dragging a label (pointer events, as My views are dragged): the place it would go before is marked.
  const [over, setOver] = useState<number | null>(null);
  const section = useRef<HTMLElement>(null);
  // A label's menu (UX-22): what it does, registered before the labels are known (filled in below).
  const labelActions = useRef<Record<string, (c: ActionContext) => void>>({});
  useActions("label", Object.fromEntries(LABEL_IDS.map((id) => [id, (c: ActionContext) => labelActions.current[id]?.(c)])));
  if (!all) return null;
  const names = all.map((l) => l.name);
  const fold = () => setFolded((f) => {
    try {
      window.localStorage.setItem("echoledger-sidebar-labels-folded", f ? "0" : "1");
    } catch {
      // Folded for this session only.
    }
    return !f;
  });
  const run = async (fn: () => Promise<void>) => {
    if (busy) return;
    setBusy(true);
    try {
      await fn();
    } catch (e) {
      sayProblem(say, errorMessage(e));
      // The label may be gone (deleted on another device: list_not_found): read them again.
      await reload();
    } finally {
      setBusy(false);
    }
  };
  /** A label shown from its menu or from the window that made it: a side panel over the page closes, as from its row. */
  const show = (key: string) => {
    onOpen(key);
    panelChosen();
  };
  const create = (name: string, color: string) => run(async () => {
    const made = await api.createList(name, color.toLowerCase());
    setLists([...all, made]);
    setCreating(false);
    show(made.key);
  });
  const move = (list: ListItem, by: -1 | 1) => moveTo(list, all.findIndex((l) => l.key === list.key) + by);
  /** The label to place `to` in the row (Move up / down, or dragged). */
  const moveTo = (list: ListItem, to: number) => run(async () => {
    const at = all.findIndex((l) => l.key === list.key);
    if (at < 0 || to < 0 || to >= all.length || to === at) return;
    const next = [...all];
    next.splice(at, 1);
    next.splice(to, 0, list);
    setLists(next);
    // A refusal puts the order back as the server has it (run reads it again).
    setLists(await api.orderLists(next.map((l) => l.key)));
  });
  /** labels_v2's editor: a new label (shown at once), or the changes to one (labelActions: only what changed is sent). */
  const save = async (fields: LabelFields, list: ListItem | null) => {
    const { saved, row, relabelled } = await saveLabel(fields, list, all);
    setLists(row);
    if (!list) {
      setCreating(false);
      if (saved) show(saved.key);
      return;
    }
    setEditing(null);
    if (!saved) return;
    if (current === list.key && saved.key !== list.key) onOpen(saved.key);
    if (relabelled) onLibraryChanged();
    say(t("Saved"));
  };
  const rename = (list: ListItem, name: string) => run(async () => {
    const saved = await api.updateList(list.key, { name });
    setLists(all.map((l) => (l.key === list.key ? saved : l)));
    if (current === list.key) onOpen(saved.key);
    setEditing(null);
    onLibraryChanged();
    say(t("Renamed to :name", { name: saved.name }));
  });
  /** Colour › a colour (UX-22): set at once. */
  const setColourOf = (list: ListItem, name: keyof typeof LABEL_COLOURS) => run(async () => {
    const saved = await api.updateList(list.key, { color: LABEL_COLOURS[name].toLowerCase() });
    setLists(all.map((l) => (l.key === list.key ? saved : l)));
    onLibraryChanged();
  });
  // A label's menu (UX-22, 3b), from actions.json: Show recordings | Rename… · Colour › · Move up · Move down |
  // Delete label… (its recordings stay).
  const listOf = (c: ActionContext) => all.find((l) => l.key === c.targets?.[0]);
  labelActions.current = {
    "label.showRecordings": (c) => { const l = listOf(c); if (l) show(l.key); },
    "file.rename": (c) => { const l = listOf(c); if (l) edit("rename", l); },
    "label.edit": (c) => { const l = listOf(c); if (l) edit("edit", l); },
    "label.colour": (c) => { const l = listOf(c); if (l && c.value && c.value in LABEL_COLOURS) void setColourOf(l, c.value as keyof typeof LABEL_COLOURS); },
    "view.moveUp": (c) => { const l = listOf(c); if (l) void move(l, -1); },
    "view.moveDown": (c) => { const l = listOf(c); if (l) void move(l, 1); },
    "label.delete": (c) => { const l = listOf(c); if (l) edit("delete", l); },
  };
  const labelMenu = (list: ListItem): MenuItem[] => {
    const i = all.findIndex((l) => l.key === list.key);
    const ctx: ActionContext = { platform: currentPlatform(), targets: [list.key], kind: "label" };
    const now = labelColourName(list.color);
    const colourName = colourNames();
    const colours = (Object.keys(LABEL_COLOURS) as (keyof typeof LABEL_COLOURS)[]).map((name) => ({
      value: name, label: colourName[name], checked: now === name,
    }));
    if (labelsV2) {
      return contextItems(LABEL_V2, ctx)
        .filter((item) => !(item.action === "view.moveUp" && i === 0) && !(item.action === "view.moveDown" && i === all.length - 1));
    }
    return contextItems(LABEL, ctx, { "label.colour": choiceItems("label.colour", colours, ctx).map((item) => ({ ...item, radio: true })) })
      .filter((item) => !(item.action === "view.moveUp" && i === 0) && !(item.action === "view.moveDown" && i === all.length - 1));
  };
  const openMenu = (list: ListItem, where: { x: number; y: number }) => {
    if (currentPlatform() !== "macos") return setMenu({ list, at: where });
    void popupNative(labelMenu(list), where).then((shown) => { if (!shown) setMenu({ list, at: where }); });
  };
  const remove = (list: ListItem) => run(async () => {
    const { undoable } = await deleteLabel(list);
    setLists(all.filter((l) => l.key !== list.key));
    if (current === list.key) onGone();
    setEditing(null);
    onLibraryChanged();
    // labels_v2: Undo for as long as the toast shows (the server keeps it a minute), from a server that says it can.
    const gone = t(":name deleted · its recordings are still in your Library", { name: list.name });
    if (labelsV2 && undoable) say(gone, { label: t("Undo"), run: () => void restore(list) });
    else say(gone);
  });
  /** Undo: the label back in its place, and on the recordings that lost it. */
  const restore = async (list: ListItem) => {
    try {
      const { back, row } = await restoreLabel(list, lists ?? []);
      setShared(row);
      onLibraryChanged();
      say(t(":name is back", { name: back.name }));
    } catch (e) {
      sayProblem(say, errorMessage(e));
    }
  };
  const edit = (kind: Editing["kind"], list: ListItem) => {
    setEditing({ kind, list });
  };
  const question = editing && labelsV2 ? deleteQuestion(editing.list, counts[editing.list.key] ?? editing.list.count ?? 0) : null;
  const asked = editing ? deleteListWords(editing.list.name, {
    title: (name) => question?.title ?? t("Delete :name?", { name }),
    body: question?.body ?? t("Its recordings stay in your Library; only the label goes."),
    confirm: t("Delete"), cancel: t("Cancel"),
  }) : null;
  const words = labelWords();
  const reserved = reservedNames();
  // Rename: a label already called by a view's name in this language (made on the phone, or before this one was
  // reserved) keeps it without a word against it; any other view's name is still refused.
  const own = (editing?.list.name ?? "").trim().toLowerCase();
  const keepOwn = reserved.filter((r) => r.trim().toLowerCase() !== own);
  return (
    <section className="el-nav-section" aria-label={words.section} ref={section}>
      <div className="el-nav-section__head">
        <button type="button" className="el-nav-section__title el-caption" aria-expanded={!folded} onClick={fold}>
          <Icon icon={folded ? Icons.ChevronEndIcon : Icons.ChevronDownIcon} directional />{words.section}
        </button>
        <Button size="sm" variant="quiet" className="el-nav-section__add" icon={Icons.PlusIcon} aria-label={words.add} title={words.add} aria-haspopup="dialog" onClick={() => setCreating(true)} />
      </div>
      {!folded && labelsV2 && all.length === 0 && (
        <div className="el-nav-empty">
          <p className="el-nav-empty__text el-caption">{t("Labels help you sort recordings.")}</p>
          <button type="button" className="el-nav-item el-nav-item--row el-nav-item--add" aria-haspopup="dialog" onClick={() => setCreating(true)}>
            <Icon icon={Icons.PlusIcon} /><span className="el-nav-item__label">{words.add}</span>
          </button>
        </div>
      )}
      {!folded && !(labelsV2 && all.length === 0) && (
        <ul className="el-nav-list" aria-label={words.section}>
          {all.map((l, i) => (
            <li key={l.key} className={`el-nav-row${labelsV2 && over === i ? " el-nav-row--drop" : ""}`} {...(labelsV2 ? { [REORDER_ATTRIBUTE]: i } : {})}
              onPointerDown={labelsV2 ? (e) => {
                if ((e.target as HTMLElement).closest(".el-nav-row__more")) return;
                beginReorder(e, setOver, (index) => { const to = index > i ? index - 1 : index; if (to !== i) void moveTo(l, to); });
              } : undefined}
              onContextMenu={(e) => { e.preventDefault(); openMenu(l, { x: e.clientX, y: e.clientY }); }}>
              <button type="button" className="el-nav-item el-nav-item--row" aria-current={current === l.key ? "page" : undefined}
                aria-label={`${l.name}, ${counts[l.key] ?? 0}`} onClick={() => { if (!(labelsV2 && dragJustEnded())) onOpen(l.key); }}
                onKeyDown={(e) => { if (e.key === "ContextMenu" || (e.shiftKey && e.key === "F10")) { e.preventDefault(); openMenu(l, menuPointFor(e.currentTarget)); } }}>
                {labelsV2 ? <LabelMark name={l.name} colour={l.color} icon={l.icon} decorative /> : <LabelDot name={l.name} colour={l.color} decorative />}
                <span className="el-nav-item__label" dir={lineDir(l.name)}>{l.name}</span>
                {(counts[l.key] ?? 0) > 0 && <>{" "}<span className="el-nav-item__count el-caption el-num">{counts[l.key]}</span></>}
              </button>
              <Button size="sm" variant="quiet" className="el-nav-row__more" icon={labelsV2 ? Icons.ChevronDownIcon : Icons.MoreIcon} aria-label={t("More for :name", { name: l.name })} aria-haspopup="menu"
                onClick={(e) => openMenu(l, menuPointFor(e.currentTarget))} data-index={i} />
            </li>
          ))}
          {/* labels_v2: the end of the list, to drag a label to last: shown only while one is dragged. */}
          {labelsV2 && all.length > 0 && <li className={`el-nav-row--end${over === all.length ? " el-nav-row--drop" : ""}`} aria-hidden="true" {...{ [REORDER_ATTRIBUTE]: all.length }} />}
          {all.length === 0 && (
            <li>
              <button type="button" className="el-nav-item el-nav-item--row el-nav-item--add" aria-haspopup="dialog" onClick={() => setCreating(true)}>
                <Icon icon={Icons.PlusIcon} /><span className="el-nav-item__label">{words.add}</span>
              </button>
            </li>
          )}
        </ul>
      )}
      {menu && (() => {
        const i = all.findIndex((l) => l.key === menu.list.key);
        const list = all[i];
        if (!list) return null;
        return (
          <ContextMenu label={list.name} at={menu.at} onClose={() => setMenu(null)}
            items={labelMenu(list)} />
        );
      })()}
      {labelsV2 && (creating || editing?.kind === "edit") && (
        <LabelEditor label={creating ? null : editing?.list ?? null} lists={all} reserved={reserved}
          onClose={() => { setCreating(false); setEditing(null); }}
          onSave={(fields) => save(fields, creating ? null : editing?.list ?? null)} />
      )}
      <NewListDialog open={creating && !labelsV2} onClose={() => setCreating(false)} existing={names} reserved={reserved} usedColours={all.map((l) => l.color)}
        words={{ ...words.newDialog, ...nameWords(words.newDialog.duplicate, reserved) }} onCreate={(name, color) => void create(name, color)} />
      <RenameListDialog open={editing?.kind === "rename"} name={editing?.list.name ?? ""} existing={names} reserved={keepOwn}
        words={{ ...words.renameDialog, ...nameWords(words.renameDialog.duplicate, keepOwn) }}
        onClose={() => setEditing(null)} onRename={(name) => editing && void rename(editing.list, name)} />
      <Dialog open={editing?.kind === "delete"} alert title={asked?.title ?? ""} description={asked?.body} onClose={() => setEditing(null)} closeLabel={t("Close")}
        actions={<><Button onClick={() => setEditing(null)}>{asked?.cancel}</Button><Button variant="danger" loading={busy} loadingLabel={t("Deleting…")} onClick={() => editing && void remove(editing.list)}>{asked?.confirm}</Button></>} />
    </section>
  );
}

/**
 * The dialog for a new label from a recording's Labels ▸ New label… (or Create label “xyz”): made, then the recordings
 * go in it. With labels_v2 it is the label editor (name, colour, icon).
 */
export function NewLabelFor({ ids, name, onClose, onMade, labelsV2 = false }: { ids: readonly string[]; name?: string; onClose: () => void; onMade: (list: ListItem, ids: readonly string[]) => void; labelsV2?: boolean }) {
  const { lists: all, setLists } = useLists();
  useLanguage();
  const words = labelWords();
  const reserved = reservedNames();
  if (labelsV2) {
    return (
      <LabelEditor initialName={name} lists={all ?? []} reserved={reserved} onClose={onClose}
        onSave={async (fields) => {
          const made = await api.createList(fields.name, fields.color, fields.icon);
          setLists([...(all ?? []), made]);
          if (fields.icon) rememberIcon(fields.icon);
          onClose();
          onMade(made, ids);
        }} />
    );
  }
  const create = async (name: string, color: string) => {
    const made = await api.createList(name, color.toLowerCase());
    setLists([...(all ?? []), made]);
    onClose();
    onMade(made, ids);
  };
  return (
    <NewListDialog open initialName={name} onClose={onClose} existing={(all ?? []).map((l) => l.name)} reserved={reserved} usedColours={(all ?? []).map((l) => l.color)}
      words={{ ...words.newDialog, ...nameWords(words.newDialog.duplicate, reserved) }} onCreate={(name, color) => void create(name, color).catch(() => undefined)} />
  );
}
