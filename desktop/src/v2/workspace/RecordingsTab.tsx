// A project's Recordings tab in the new look, with everything today's has: search (titles, and what was said in its
// transcripts), the sort, "Include its folders", its folders, dragging a recording onto another project in the
// sidebar (moved there), and its filing rules. Its words are the window's language (D-261); a recording's, a folder's
// and a project's name is its own.
import { RecordingRow } from "../library/RecordingRow";
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { api, type ClientFolder, type LibraryItem, type SearchResult, type ViewsSummary } from "../../lib/ipc";
import { asNew } from "../../lib/importing";
import { searchItems, sortItems, type SortKey } from "../../lib/library";
import { projectRecordings } from "../../lib/projects";
import { beginRecordingDrag, dragJustEnded, dragLabel } from "../../lib/dragMove";
import { snippetParts } from "../../lib/player";
import { timestamp } from "../../lib/format";
import { BackToTop, Button, Card, Checkbox, EmptyState, Icons, List, ListRow, ListSection, Loading, SearchField, Select, SkeletonRow } from "../components";
import { comingModel, dayGroups, rowModel, type RowModel } from "../library/model";
import { useFreshIds } from "../library/liveLibrary";
import { rowLabels, useLabelsByKey } from "../library/lists";
import { lineDir, t, useLanguage } from "../../i18n";

/** The sorts, their names in the window's language (read when shown). */
export const PROJECT_SORTS: readonly { value: SortKey; label: string }[] = [
  { value: "newest", get label() { return t("Newest first"); } }, { value: "oldest", get label() { return t("Oldest first"); } },
  { value: "title", get label() { return t("Name A–Z"); } }, { value: "longest", get label() { return t("Longest first"); } },
];

/** A found recording's name: its title, or the app's word for one with none (lib/library's recordingName, in the window's language). */
const hitName = (title: string | null | undefined): string => title?.trim() || t("Recording");

/** A line of the app's own words around a name, read in its own words' direction (dir="auto" in English, as before). */
const Said = ({ children }: { children: string }) => <span dir={lineDir(children)}>{children}</span>;

export function RecordingsTab({ project, projects, items, itemsFailed, folders, onRetry, onOpenRecording, onOpenProject, onMoveRecordings, onLibrary, rules, summaryFor, onTheirWay, above, again, labelsV2 = false }: {
  project: { id: string; name: string };
  projects: readonly ClientFolder[];
  items: LibraryItem[] | null;
  itemsFailed: boolean;
  folders: { id: string; name: string; count: number }[];
  onRetry: () => void;
  onOpenRecording: (id: string, ms?: number) => void;
  onOpenProject?: (id: string) => void;
  onMoveRecordings?: (ids: string[], projectId: string | null) => void;
  onLibrary: () => void;
  rules?: ReactNode;
  /** A row's views as the Library knows them ("Converting to Roman Urdu… 60%"). */
  summaryFor?: (item: LibraryItem) => ViewsSummary | null;
  /**
   * What is on its way into the project (the Library's queue, only this project's): above the list. It draws the files
   * that are transcribed or improved as rows of this list (`row`).
   */
  onTheirWay?: (row: (item: LibraryItem) => ReactNode) => ReactNode;
  /** The recordings that stand up there: their own rows are left out, so none stands twice. */
  above?: ReadonlySet<string>;
  /** A failed recording's Try again, as in the Library (tryAgain.tsx). */
  again?: (item: LibraryItem) => ReactNode;
  /** labels_v2: the rows' labels as the Library's chips (icon and name), not dots. */
  labelsV2?: boolean;
}) {
  useLanguage();
  const labelsByKey = useLabelsByKey(labelsV2);
  const [query, setQuery] = useState("");
  const [sort, setSort] = useState<SortKey>("newest");
  const [nested, setNested] = useState(false);
  const [found, setFound] = useState<SearchResult["data"]>([]);
  const withFolders = nested && folders.length > 0;
  const all = useMemo(() => (items ? projectRecordings(items, projects.length ? projects : [project as ClientFolder], project.id, withFolders) : null), [items, projects, project, withFolders]);
  const shown = useMemo(() => (all ? sortItems(searchItems(all, query), sort) : null), [all, query, sort]);
  const rows = above?.size ? (shown ?? []).filter((i) => !above.has(i.id)) : shown ?? [];

  // What was said: the server's transcript search in this project.
  useEffect(() => {
    const q = query.trim();
    if (q.length < 2) {
      setFound([]);
      return;
    }
    let alive = true;
    const timer = window.setTimeout(() => {
      api.searchLibrary({ q, clientId: project.id }).then((r) => alive && setFound((r?.data ?? []).filter((d) => d.hits.length > 0)), () => alive && setFound([]));
    }, 350);
    return () => {
      alive = false;
      window.clearTimeout(timer);
    };
  }, [query, project.id]);

  // A row that just arrived (imported, moved here, filed by a rule) is tinted for a moment, in its place.
  const fresh = useFreshIds(all ? all.map((i) => i.id) : null, project.id);
  const viewsOf = (item: LibraryItem) => (summaryFor ? summaryFor(item) : item.transcript?.views);
  // The Library's own row (RecordingRow): the same mark, title, live state, first words, time and length.
  const draw = (item: LibraryItem, r: RowModel, arrived: boolean) => (
    <RecordingRow key={item.id} item={item} r={r} compact={false} choosing={false} picked={false} fresh={arrived}
      labels={rowLabels(item, labelsByKey, labelsV2)} labelChips={labelsV2}
      recovered={null} again={again?.(item)} onContextMenu={() => undefined}
      onPointerDown={(e) => { if (onMoveRecordings) beginRecordingDrag(e, () => ({ ids: [item.id], label: dragLabel([item.title]) }), onMoveRecordings); }}
      onClick={() => { if (!dragJustEnded()) onOpenRecording(item.id); }} />
  );
  const row = (item: LibraryItem) => {
    const base = rowModel(asNew(item), undefined, viewsOf(item));
    // A recording of one of its folders says the folder first.
    const inFolder = item.client && item.client.id !== project.id ? item.client.name : null;
    return draw(item, inFolder ? { ...base, meta: `${inFolder} · ${base.meta}` } : base, fresh.has(item.id));
  };

  return (
    <div className="el-workspace-tab el-back-top-room">
      {folders.length > 0 && (
        <Card className="el-workspace-folders">
          <List label={t("Folders")} className="el-group__rows">
            <ListSection title={t("Folders")} />
            {folders.map((f) => (
              <ListRow key={f.id} compact iconStyle="plain" icon={Icons.FolderIcon} title={f.name} value={f.count ? String(f.count) : undefined} chevron
                onClick={onOpenProject ? () => onOpenProject(f.id) : undefined} />
            ))}
          </List>
        </Card>
      )}
      {onTheirWay?.((item) => draw(item, comingModel(item, viewsOf(item)), false))}
      <div className="el-workspace-tools">
        <SearchField label={t("Search :name", { name: project.name })} clearLabel={t("Clear search")} value={query} onChange={setQuery} />
        <Select label={t("Sort recordings")} hideLabel value={sort} onChange={(v) => setSort(v as SortKey)} options={PROJECT_SORTS.map((s) => ({ value: s.value, label: s.label }))} className="el-workspace-sort" />
        {folders.length > 0 && <Checkbox label={t("Include its folders")} checked={nested} onChange={(e) => setNested(e.target.checked)} />}
      </div>
      {found.length > 0 && (
        <Card>
          <List label={t("Matches in transcripts")} className="el-group__rows">
            <ListSection title={t("In transcripts")} />
            {found.flatMap((r) => r.hits.slice(0, 3).map((h) => (
              <ListRow key={`${h.transcript_id}-${h.segment_index}`} compact iconStyle="plain" icon={Icons.PlayIcon}
                title={hitName(r.session.title)} label={t("Play :name from :time", { name: hitName(r.session.title), time: timestamp(h.start_ms) })}
                meta={<>{h.speaker}: {snippetParts(h.snippet, h.highlights).map((p, i) => (p.hit ? <mark key={i} className="el-mark">{p.text}</mark> : <span key={i}>{p.text}</span>))}</>}
                value={timestamp(h.start_ms)} onClick={() => onOpenRecording(r.session.id, h.start_ms)} />
            )))}
          </List>
        </Card>
      )}
      {itemsFailed && !items ? (
        <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("The recordings didn't load")} body={<Said>{t("EchoLedger couldn't read the library. Recordings on this computer are safe.")}</Said>}
          action={<Button onClick={onRetry}>{t("Try again")}</Button>} />
      ) : !shown ? (
        <Loading label={t("Loading recordings")}>{Array.from({ length: 4 }, (_, i) => <SkeletonRow key={i} />)}</Loading>
      ) : all!.length === 0 ? (
        <EmptyState icon={Icons.FolderIcon} title={t("No recordings in this project yet")}
          body={<Said>{t("Recordings filed under :name show up here. Drag recordings from the Library onto it in the sidebar, or use Move.", { name: project.name })}</Said>}
          action={<Button onClick={onLibrary}>{t("Open Library")}</Button>} />
      ) : shown.length === 0 ? (
        <EmptyState icon={Icons.SearchIcon} title={t("No recordings match")} body={t("Try another word, or clear the search.")} action={<Button onClick={() => setQuery("")}>{t("Clear search")}</Button>} />
      ) : sort === "newest" || sort === "oldest" ? (
        <List label={t("Recordings")}>
          {/* The day headings are the app's words (Today, Yesterday, This week, Earlier), said in the window's language. */}
          {dayGroups(rows).map((g) => [<ListSection key={g.label} title={t(g.label)} />, ...g.items.map((item) => row(item))])}
        </List>
      ) : (
        <List label={t("Recordings")}>{rows.map((item) => row(item))}</List>
      )}
      {rules}
      {(shown?.length ?? 0) > 0 && <BackToTop first=".el-row__hit" />}
    </div>
  );
}
