// All projects in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN 2): the title "Projects" with one line on
// what a project is; tabs Your projects, Archived and Shared with me; search, Sort (Last activity, Name, Date created)
// and Grid or List, both kept for the account on this computer; New project (the one primary button) and Request
// files. Each project is a card (its mark, name, description, counts, pin), pinned first; its chevron, a right click
// and Shift+F10 open the project menu. Every word is the window's language; a project's name and description are its own.
import { useEffect, useMemo, useState, type KeyboardEvent, type MouseEvent, type ReactNode } from "react";
import { api, errorMessage, type ClientFolder, type LibraryItem, type SharedItem } from "../../lib/ipc";
import { whenParts } from "../../lib/format";
import { placeText } from "../../lib/placeNames";
import { nestedCount, projectRecordings } from "../../lib/projects";
import { lineDir, t, tc, useLanguage } from "../../i18n";
import { Banner, Button, EmptyState, Icon, Icons, Loading, SearchField, Segmented, SkeletonRow, Tabs } from "../components";
import { Menu, menuPointFor } from "../components/Menu";
import { PanelToggle } from "../shell/NavRail";
import { usePageTitle } from "../pageTitle";
import { useServerCheck } from "../library/liveLibrary";
import { useProjectMenu } from "../shell/ProjectMenu";
import { onProjectsAccount, projectsAccountNow, readKept, writeKept } from "../shell/kept";
import { firstProjectPoints, noProjects } from "../workspace/ProjectsListV2";
import { ProjectIcon } from "./ProjectIcon";
import type { ProjectLooks } from "./looks";

export type AllProjectsTab = "mine" | "archived" | "shared";
export type AllProjectsSort = "activity" | "name" | "created";
export type AllProjectsView = "grid" | "list";
export const ALL_PROJECTS_SORTS: readonly { value: AllProjectsSort; label: string }[] = [
  { value: "activity", label: "Last activity" },
  { value: "name", label: "Name" },
  { value: "created", label: "Date created" },
];
export const SORT_KEY = "echoledger-v2-all-projects-sort";
export const VIEW_KEY = "echoledger-v2-all-projects-view";

export type AllProjectsV2Props = {
  /** Every project; null while they load. */
  projects: readonly ClientFolder[] | null;
  error: string | null;
  onRetry: () => void;
  /** The saved library: each project's recordings and last call. */
  items: readonly LibraryItem[];
  onOpen: (id: string) => void;
  onNew: () => void;
  /** Request files (when the server has request links). */
  onRequest?: (() => void) | null;
  /** Opens a project a teammate sent, in Shared with me; without it there is no Shared with me tab. */
  onOpenShared?: ((sharedId: string) => void) | null;
};

/** A choice kept for the account on this computer (the default until the account is known), read again for another. */
function useKeptChoice<T extends string>(key: string, values: readonly T[], fallback: T): [T, (value: T) => void] {
  const read = () => {
    const kept = readKept(key, projectsAccountNow());
    return (values as readonly string[]).includes(kept ?? "") ? (kept as T) : fallback;
  };
  const [value, setValue] = useState<T>(read);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => onProjectsAccount(() => setValue(read())), []);
  return [value, (next) => { writeKept(key, projectsAccountNow(), next); setValue(next); }];
}

/** When anything last happened in a project (the server's word, or its newest recording, its folders' included). */
export function lastActivity(project: ClientFolder, projects: readonly ClientFolder[], items: readonly LibraryItem[]): number | null {
  const times = [project.last_activity_at, projectRecordings(items, projects, project.id, true)[0]?.started_at]
    .map((iso) => (iso ? Date.parse(iso) : NaN)).filter((ms) => !Number.isNaN(ms));
  return times.length ? Math.max(...times) : null;
}

/**
 * The cards' order: pinned first, then the latest activity first (none last), the newest first (a project's id is a
 * ULID, so its order is when it was made), or by name; ties by name.
 */
export function allProjectsOrder(sort: AllProjectsSort, activity: ReadonlyMap<string, number | null>) {
  return (a: ClientFolder, b: ClientFolder) => {
    const pinned = Number(!!b.pinned) - Number(!!a.pinned);
    if (pinned) return pinned;
    if (sort === "activity") {
      const x = activity.get(a.id) ?? -Infinity;
      const y = activity.get(b.id) ?? -Infinity;
      if (x !== y) return y > x ? 1 : -1;
    }
    if (sort === "created" && a.id !== b.id) return a.id < b.id ? 1 : -1;
    return a.name.localeCompare(b.name);
  };
}

/** "3 recordings · 1 file · Last call Today" (files once the server counts them), in the window's language. */
export function cardLine(project: ClientFolder, projects: readonly ClientFolder[], items: readonly LibraryItem[]): string {
  const count = nestedCount(project, items, projects);
  const parts = [count === 0 ? t("No recordings yet") : tc(":count recording|:count recordings", count)];
  if (typeof project.file_count === "number" && project.file_count > 0) parts.push(tc(":count file|:count files", project.file_count));
  const day = whenParts(projectRecordings(items, projects, project.id, true)[0]?.started_at)?.day;
  if (day && count > 0) parts.push(t("Last call :date", { date: day }));
  return parts.join(" · ");
}

/** Its name or description holds the search (any case). */
const matches = (query: string, ...texts: (string | null | undefined)[]) => {
  const q = query.trim().toLocaleLowerCase();
  return !q || texts.some((text) => !!text && text.toLocaleLowerCase().includes(q));
};

type TileProps = {
  view: AllProjectsView;
  looks: ProjectLooks;
  name: string;
  /** Where a folder sits, shown when a search finds it. */
  context?: string | null;
  description?: string | null;
  line: string;
  pinned?: boolean;
  onOpen: () => void;
  onMenu?: ((at: { x: number; y: number }) => void) | null;
};

/** A project as a card (Grid) or a row (List): the whole of it opens; its chevron, a right click or Shift+F10 the menu. */
function Tile({ view, looks, name, context, description, line, pinned, onOpen, onMenu }: TileProps) {
  const keyDown = (e: KeyboardEvent<HTMLButtonElement>) => {
    if (!onMenu || !((e.shiftKey && e.key === "F10") || e.key === "ContextMenu")) return;
    e.preventDefault();
    onMenu(menuPointFor(e.currentTarget));
  };
  const contextMenu = (e: MouseEvent<HTMLButtonElement>) => {
    if (!onMenu) return;
    e.preventDefault();
    onMenu({ x: e.clientX, y: e.clientY });
  };
  return (
    <li className={`el-pv2-tile el-pv2-tile--${view}`}>
      <button type="button" className="el-pv2-tile__main" onClick={onOpen} onContextMenu={contextMenu} onKeyDown={keyDown}>
        <ProjectIcon project={looks} size="md" />
        <span className="el-pv2-tile__text">
          <span className="el-pv2-tile__head">
            <span className="el-body-strong el-pv2-tile__name" dir="auto">{name}</span>
            {pinned && <span className="el-pv2-tile__pin" title={t("Pinned")}><Icon icon={Icons.PinIcon} /><span className="el-visually-hidden">{t(", pinned")}</span></span>}
          </span>
          {context && <span className="el-caption el-secondary el-pv2-tile__context" dir={lineDir(context)}>{context}</span>}
          {description && <span className="el-secondary el-pv2-tile__description" dir="auto">{description}</span>}
          <span className="el-caption el-secondary el-pv2-tile__line" dir={lineDir(line)}>{line}</span>
        </span>
      </button>
      {onMenu && (
        <button type="button" className="el-pv2-tile__more" aria-label={t("More for :name", { name })} title={t("More for :name", { name })}
          onClick={(e) => onMenu(menuPointFor(e.currentTarget))}>
          <Icon icon={Icons.ChevronDownIcon} />
        </button>
      )}
    </li>
  );
}

export function AllProjectsV2({ projects, error, onRetry, items, onOpen, onNew, onRequest, onOpenShared }: AllProjectsV2Props) {
  useLanguage();
  // Its counts follow the server while it is open (a call recorded on the phone): the host reads the list on the news.
  useServerCheck();
  const menu = useProjectMenu();
  const [tab, setTab] = useState<AllProjectsTab>("mine");
  const [query, setQuery] = useState("");
  const [sort, setSort] = useKeptChoice<AllProjectsSort>(SORT_KEY, ["activity", "name", "created"], "activity");
  const [view, setView] = useKeptChoice<AllProjectsView>(VIEW_KEY, ["grid", "list"], "grid");
  const [shared, setShared] = useState<SharedItem[] | null>(null);
  const [sharedError, setSharedError] = useState<string | null>(null);
  const sharing = !!onOpenShared;

  // What teammates sent is read when its tab is first opened (and on Try again), not with every visit to the page.
  useEffect(() => {
    if (tab !== "shared" || shared || sharedError) return;
    let live = true;
    api.sharedWithMe().then(
      (r) => { if (live) setShared((r?.data ?? []).filter((i) => i.kind === "project" && !!i.client)); },
      (e) => { if (live) setSharedError(errorMessage(e)); },
    );
    return () => { live = false; };
  }, [tab, shared, sharedError]);

  const all = projects ?? [];
  const byId = useMemo(() => new Map(all.map((p) => [p.id, p])), [all]);
  const activity = useMemo(() => new Map(all.map((p) => [p.id, lastActivity(p, all, items)])), [all, items]);
  const order = useMemo(() => allProjectsOrder(sort, activity), [sort, activity]);
  /** A tab's projects: the top ones (a folder is inside its project), or, while searching, any that match. */
  const listed = (archived: boolean) => {
    const own = all.filter((p) => !!p.archived === archived);
    const top = own.filter((p) => !p.parent_id || !own.some((o) => o.id === p.parent_id));
    return (query.trim() ? own.filter((p) => matches(query, p.name, p.description)) : top).sort(order);
  };
  const mine = useMemo(() => listed(false), [all, query, order]); // eslint-disable-line react-hooks/exhaustive-deps
  const archived = useMemo(() => listed(true), [all, query, order]); // eslint-disable-line react-hooks/exhaustive-deps
  const mineCount = useMemo(() => all.filter((p) => !p.archived && (!p.parent_id || !byId.has(p.parent_id))).length, [all, byId]);
  const archivedCount = useMemo(() => all.filter((p) => p.archived && (!p.parent_id || !byId.get(p.parent_id)?.archived)).length, [all, byId]);
  const sharedShown = useMemo(() => (shared ?? []).filter((i) => matches(query, i.client?.name, i.note))
    .sort((a, b) => (b.sent_at ?? "").localeCompare(a.sent_at ?? "")), [shared, query]);

  const none = !!projects && projects.length === 0;
  const inTitleRow = usePageTitle({ title: placeText("name"), count: mineCount > 0 ? mineCount : null });
  const requestButton = onRequest && (
    <Button icon={Icons.RequestFilesIcon} title={t("A link anyone can use to send you voice notes and files")} onClick={onRequest}>{t("Request files")}</Button>
  );
  const sortLabel = t(ALL_PROJECTS_SORTS.find((o) => o.value === sort)!.label);

  /** Where a folder sits: "In Acme Holdings › Contracts". */
  const placeOf = (p: ClientFolder) => {
    if (!p.parent_id) return null;
    const path = p.path?.length ? p.path.map((a) => a.name) : [byId.get(p.parent_id)?.name ?? t("a project")];
    return t("In :name", { name: path.join(" › ") });
  };
  const projectTile = (p: ClientFolder) => (
    <Tile key={p.id} view={view} looks={p} name={p.name} description={p.description} line={cardLine(p, all, items)} pinned={p.pinned}
      context={query.trim() ? placeOf(p) : null} onOpen={() => onOpen(p.id)} onMenu={(at) => menu.openAt(p, at)} />
  );
  const tiles = (children: ReactNode) => <ul className={`el-pv2-tiles el-pv2-tiles--${view}`} aria-label={placeText("name")}>{children}</ul>;
  const nothingFound = <EmptyState icon={Icons.SearchIcon} title={t("No project matches")} />;

  const toolbar = (
    <div className="el-pv2-toolbar">
      <SearchField label={t("Search projects")} value={query} onChange={setQuery} className="el-pv2-toolbar__search" />
      {tab !== "shared" && (
        <Menu label={t("Sort projects")} align="end"
          items={ALL_PROJECTS_SORTS.map((o) => ({ label: t(o.label), radio: true, checked: o.value === sort, onPick: () => setSort(o.value) }))}
          button={{ variant: "quiet", icon: Icons.SortIcon, iconEnd: Icons.ChevronDownIcon, text: t("Sort: :sort", { sort: sortLabel }) }} />
      )}
      <Segmented label={t("Show as")} value={view} onChange={setView}
        options={[{ value: "grid", label: t("Grid") }, { value: "list", label: t("List") }]} />
    </div>
  );

  const panel = () => {
    if (tab === "shared") {
      if (sharedError) {
        return (
          <Banner tone="danger" icon={Icons.ErrorIcon} action={<Button size="sm" onClick={() => setSharedError(null)}>{t("Try again")}</Button>}>
            {t("Couldn't load everything. :error", { error: sharedError })}
          </Banner>
        );
      }
      if (!shared) return <Loading label={t("Loading what was shared with you…")}>{[0, 1].map((n) => <SkeletonRow key={n} />)}</Loading>;
      if (shared.length === 0) {
        return <EmptyState icon={Icons.UsersIcon} title={t("Nothing sent to you yet")} body={t("When a teammate sends you a recording or a project, it shows here.")} />;
      }
      if (sharedShown.length === 0) return nothingFound;
      return tiles(sharedShown.map((i) => {
        const client = i.client!;
        const from = i.from?.name ? t("From :name", { name: i.from.name }) : t("Shared with me");
        return (
          <Tile key={i.id} view={view} looks={client} name={client.name} description={i.note} line={i.saved_at ? `${from} · ${t("Saved")}` : from}
            onOpen={() => onOpenShared?.(i.id)} />
        );
      }));
    }
    const list = tab === "mine" ? mine : archived;
    if (list.length > 0) return tiles(list.map(projectTile));
    if (query.trim()) return nothingFound;
    return tab === "mine"
      ? <EmptyState icon={Icons.FolderIcon} title={noProjects()} action={<Button variant="primary" icon={Icons.PlusIcon} onClick={onNew}>{t("New project")}</Button>} />
      : <EmptyState icon={Icons.FolderIcon} title={t("No archived projects")} body={t("Archived projects show here.")} />;
  };

  return (
    <div className="el-page el-pv2-page" data-v2="all-projects">
      <header className="el-page__head">
        {!inTitleRow && <PanelToggle />}
        <div className="el-page__titles">
          {!inTitleRow && <h1 className="el-title-l">{placeText("name")}</h1>}
          <p className="el-secondary el-pv2-page__line">{t("Keep each client's calls, voice notes and files in one place.")}</p>
        </div>
        {!none && projects && (
          <div className="el-page__actions">
            {requestButton}
            <Button variant="primary" icon={Icons.PlusIcon} onClick={onNew}>{t("New project")}</Button>
          </div>
        )}
      </header>
      {error && (
        <Banner tone="danger" icon={Icons.ErrorIcon} testId="projects-error" action={<Button size="sm" onClick={onRetry}>{t("Try again")}</Button>}>
          {`${t("Couldn't load the projects.")} ${error}`}
        </Banner>
      )}
      {projects === null && !error ? (
        <Loading label={t("Loading projects")}>{[0, 1, 2].map((n) => <SkeletonRow key={n} />)}</Loading>
      ) : none ? (
        // With no project yet: what a project is, and one way to start. Never a dialog by itself.
        <EmptyState icon={Icons.FolderIcon} title={noProjects()} points={firstProjectPoints()}
          action={<Button variant="primary" icon={Icons.PlusIcon} onClick={onNew}>{t("Create your first project")}</Button>} />
      ) : projects ? (
        <Tabs label={placeText("name")} value={tab} onChange={setTab}
          tabs={[
            { value: "mine" as const, label: t("Your projects"), count: mineCount },
            { value: "archived" as const, label: t("Archived"), count: archivedCount || null },
            ...(sharing ? [{ value: "shared" as const, label: t("Shared with me"), count: shared?.length || null }] : []),
          ]}>
          {toolbar}
          {panel()}
        </Tabs>
      ) : null}
      {menu.view}
    </div>
  );
}
