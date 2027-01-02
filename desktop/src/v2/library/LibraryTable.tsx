// The Library as a table (classic's "Show as: Table", parity.csv DT-LIB-045..056): the columns people choose (kept on
// this computer), sections as header rows, a row that opens or (selecting) ticks its recording, its own ⋮ and a
// right-click, the same as the list's rows.
import type { KeyboardEvent, MouseEvent, PointerEvent, ReactNode } from "react";
import type { LibraryItem, ViewsSummary } from "../../lib/ipc";
import { rowViewsLine } from "../../lib/progress";
import type { ItemGroup } from "../../lib/libraryGroups";
import { formatDuration, rowDate } from "../../lib/format";
import { itemState, recordingName } from "../../lib/library";
import { Badge, Icon, Icons, PickBox } from "../components";
import { RECOVERED_CHIP } from "../../lib/recovered";
import type { MenuItem } from "../components/Menu";
import { SourceAvatar, sourceOneWords } from "./SourceAvatar";
import { groupTitle, rowModel } from "./model";
import { RowMetaText, WayLine } from "./RecordingRow";
import { t } from "../../i18n";

export type Layout = "list" | "table";
export type Column = "date" | "length" | "app" | "project" | "status" | "labels" | "device";
/** Each column's name, in the window's language. */
export const COLUMN_NAMES: Record<Column, string> = {
  get date() { return t("Date"); },
  get length() { return t("Length"); },
  get app() { return t("App"); },
  get project() { return t("Project"); },
  get status() { return t("Status"); },
  get labels() { return t("Labels"); },
  get device() { return t("Device"); },
};
export const COLUMNS = Object.keys(COLUMN_NAMES) as Column[];
export const DEFAULT_COLUMNS: readonly Column[] = ["date", "length", "app", "project", "status"];

const LAYOUT_KEY = "echoledger-v2-library-layout";
const COLUMNS_KEY = "echoledger-v2-library-columns";
const read = (key: string): string | null => {
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
};
const write = (key: string, value: string) => {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // Storage can be unavailable: the choice lasts until the window closes.
  }
};
export const loadLayout = (): Layout => (read(LAYOUT_KEY) === "table" ? "table" : "list");
export const saveLayout = (l: Layout) => write(LAYOUT_KEY, l);
export function loadColumns(): Column[] {
  try {
    const saved = JSON.parse(read(COLUMNS_KEY) ?? "null");
    if (Array.isArray(saved)) return COLUMNS.filter((c) => saved.includes(c));
  } catch {
    // A bad value: the defaults.
  }
  return [...DEFAULT_COLUMNS];
}
export const saveColumns = (c: readonly Column[]) => write(COLUMNS_KEY, JSON.stringify(c));

function statusWords(state: ReturnType<typeof itemState>): string {
  switch (state) {
    case "ready": return t("Ready");
    case "processing": return t("Transcribing");
    case "failed": return t("Failed");
    case "no_audio": return t("No audio");
    case "audio_only": return t("Audio only");
  }
}
function deviceWords(device: string): string {
  switch (device) {
    case "phone": return t("Phone");
    case "desktop": return t("Computer");
    case "web": return t("Web");
    default: return "";
  }
}

function cell(item: LibraryItem, column: Column, views: ViewsSummary | null, again: ReactNode): ReactNode {
  switch (column) {
    case "date": return rowDate(item.started_at);
    case "length": return <span className="el-num">{formatDuration(item.duration_ms)}</span>;
    case "app": return <span dir="auto">{sourceOneWords(item)}</span>;
    case "project": return item.client?.name ?? t("No project");
    case "status": {
      // On its way: the ring and the words of the list's row ("Uploading… 42%", "Converting to Roman Urdu… 60%", U19).
      const r = rowModel(item, undefined, views);
      if (r.way) return <WayLine item={item} r={r} />;
      // One that failed: the sign, the words and the Try again of the list's row.
      if (r.state?.tone === "danger") return <span className="el-converting"><RowMetaText r={r} />{again}</span>;
      const converting = itemState(item) === "ready" ? rowViewsLine(views) : null;
      if (converting?.state === "failed") return <span className="el-converting el-converting--danger" data-testid="table-convert-failed"><Icon icon={Icons.ErrorIcon} size="sm" />{converting.text}</span>;
      return statusWords(itemState(item));
    }
    case "labels": return (item.labels ?? []).join(", ");
    case "device": return item.device?.name ?? (item.source_device ? deviceWords(item.source_device) : "");
  }
}

/** The Columns menu: one tick per column (Recording is always there). */
export function columnsMenu(columns: readonly Column[], onChange: (c: Column[]) => void): MenuItem[] {
  return COLUMNS.map((c) => ({
    label: COLUMN_NAMES[c], checked: columns.includes(c), keepOpen: true,
    onPick: () => onChange(columns.includes(c) ? columns.filter((x) => x !== c) : COLUMNS.filter((x) => x === c || columns.includes(x))),
  }));
}

/**
 * The whole row opens its recording, not only the name: a press beside it goes to the name's own button, with its keys and
 * its count, so there is one way to open. Not one on another control of the row, and not the end of picking words.
 */
function pressRow(e: MouseEvent<HTMLTableRowElement>) {
  if ((e.target as Element).closest("button, a, input, label, .el-table__actions") || window.getSelection()?.isCollapsed === false) return;
  const { shiftKey, metaKey, ctrlKey, altKey, detail } = e;
  e.currentTarget.querySelector(".el-table__open")?.dispatchEvent(new window.MouseEvent("click", { bubbles: true, cancelable: true, shiftKey, metaKey, ctrlKey, altKey, detail }));
}

export function LibraryTable({ groups, columns, collapsed, onFold, selecting, picked, onRow, onRowMenu, onRowPointerDown, rowActions, recovered, viewsOf, onPick, onPickAll, again }: {
  /** A checkbox before each row that picks it (the Library: no Select button); Shift ticks the range. */
  onPick?: (item: LibraryItem, e: MouseEvent<HTMLInputElement>) => void;
  /** The header's box: every row shown picked, or none (mixed while some are). */
  onPickAll?: () => void;
  /** A row's views as known last (the Library asks while they are written); its own otherwise. */
  viewsOf?: (item: LibraryItem) => ViewsSummary | null;
  /** Recordings recovered after a restart: their "Recovered" chip. */
  recovered?: ReadonlySet<string>;
  groups: readonly ItemGroup[];
  columns: readonly Column[];
  collapsed: ReadonlySet<string>;
  onFold: (key: string) => void;
  selecting: boolean;
  picked: ReadonlySet<string>;
  onRow: (item: LibraryItem, e: MouseEvent<HTMLButtonElement>) => void;
  onRowMenu: (item: LibraryItem, e: MouseEvent<HTMLElement> | KeyboardEvent<HTMLButtonElement>) => void;
  /** A press that may become a drag onto a project or the Inbox (lib/dragMove.ts), as a list row. */
  onRowPointerDown?: (item: LibraryItem, e: PointerEvent<HTMLButtonElement>) => void;
  rowActions: (item: LibraryItem) => ReactNode;
  /** A failed recording's Try again (tryAgain.tsx). */
  again?: (item: LibraryItem) => ReactNode;
}) {
  const span = columns.length + 2 + (onPick ? 1 : 0);
  return (
    <div className="el-table-wrap">
      <table className="el-table" aria-label={t("Recordings")}>
        <thead>
          <tr>
            {onPick && (
              <th scope="col" className="el-table__pick">
                {onPickAll ? (() => {
                  const shown = groups.flatMap((g) => (collapsed.has(g.key) ? [] : g.items));
                  const on = shown.filter((i) => picked.has(i.id)).length;
                  const all = shown.length > 0 && on === shown.length;
                  return <PickBox checked={all} mixed={on > 0} label={all ? t("Unselect all") : t("Select all")} keyshortcuts="Meta+A Control+A" onClick={onPickAll} />;
                })() : <span className="el-visually-hidden">{t("Select")}</span>}
              </th>
            )}
            <th scope="col">{t("Recording")}</th>
            {columns.map((c) => <th key={c} scope="col">{COLUMN_NAMES[c]}</th>)}
            <th scope="col"><span className="el-visually-hidden">{t("Actions")}</span></th>
          </tr>
        </thead>
        <tbody>
          {groups.map((g) => [
            g.label ? (
              <tr key={`g-${g.key}`} className="el-table__group">
                <th colSpan={span} scope="rowgroup">
                  <button type="button" className="el-list-section__button" aria-expanded={!collapsed.has(g.key)} onClick={() => onFold(g.key)}
                    aria-label={`${groupTitle(g)} · ${g.items.length}`}>
                    <Icon icon={Icons.ChevronDownIcon} />{groupTitle(g)}<span className="el-list-section__count"> · <span className="el-num">{g.items.length}</span></span>
                  </button>
                </th>
              </tr>
            ) : null,
            ...(collapsed.has(g.key) ? [] : g.items).map((item) => {
              const name = recordingName(item.title);
              const on = picked.has(item.id);
              return (
                <tr key={item.id} className={`el-table__row${on ? " el-table__row--picked" : ""}${selecting ? " el-table__row--picking" : ""}`}
                  data-ptr="click" onClick={pressRow} onContextMenu={(e) => { e.preventDefault(); onRowMenu(item, e); }}>
                  {onPick && (
                    <td className="el-table__pick">
                      <PickBox checked={on} label={t("Select :name", { name })} onClick={(e) => onPick(item, e)} />
                    </td>
                  )}
                  <td>
                    <button type="button" className="el-table__open" data-row-id={item.id} aria-pressed={selecting ? on : undefined}
                      aria-label={selecting ? t("Select :name", { name }) : name} onClick={(e) => onRow(item, e)} onPointerDown={onRowPointerDown ? (e) => onRowPointerDown(item, e) : undefined}
                      onKeyDown={(e) => { if (e.key === "ContextMenu" || (e.shiftKey && e.key === "F10")) { e.preventDefault(); onRowMenu(item, e); } }}>
                      {selecting ? <span className={`el-row__tick${on ? " el-row__tick--on" : ""}`} aria-hidden="true">{on && <Icon icon={Icons.CheckIcon} />}</span>
                        : <SourceAvatar item={item} size="sm" />}
                      <span className="el-table__title" dir="auto">{name}</span>
                      {item.pinned && <span className="el-row__pin"><Icon icon={Icons.PinIcon} /><span className="el-visually-hidden">{t("Pinned")}</span></span>}
                    </button>
                    {recovered?.has(item.id) && <Badge tone="accent">{t(RECOVERED_CHIP)}</Badge>}
                  </td>
                  {columns.map((c) => <td key={c} dir="auto">{cell(item, c, viewsOf ? viewsOf(item) : item.transcript?.views ?? null, again?.(item))}</td>)}
                  <td className="el-table__actions">{selecting ? null : rowActions(item)}</td>
                </tr>
              );
            }),
          ])}
        </tbody>
      </table>
    </div>
  );
}
