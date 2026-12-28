// People & projects inside the app (flag md_people), where Projects was: the list, one person's page and Teach on the real
// addresses. Nothing of before is lost: today's page of a project and today's list (archived ones, those shared with me) stand
// one press away, with a way back, and today's menu of a project is this page's menu.
import { useEffect, useMemo, useRef, useState, type ComponentType, type ReactNode } from "react";
import { Button, Icons, Menu, type IconType, type MenuItem } from "../components";
import { shortName } from "./data";
import { People } from "./People";
import { serverSource } from "./server";
import { wordsOf, type PeopleLang } from "./words";

export interface PeopleInAppProps {
  lang: PeopleLang;
  /** The project the app has open, or null for the list. */
  project: { id: string; name: string } | null;
  projectId: string | null;
  onProject: (id: string | null) => void;
  onOpenRecording: (id: string, ms: number) => void;
  /** The names or places of recordings changed here: the rest of the app reads them again. */
  onChanged: () => void;
  /** The checks of a call are on for this person (md_check): a sentence can be tried. */
  tries?: boolean;
  /** Texts can be added to learn from (md_window). */
  texts?: boolean;
  /** A call has a page for the other person (md_page). */
  pages?: boolean;
  /** New whenever the app's own projects changed. */
  version: unknown;
  /** Today's menu of the open project. */
  menu?: readonly { label: string; onPick: () => void; danger?: boolean; icon?: ComponentType<{ className?: string }> }[];
  onRequest?: (() => void) | null;
  /** Today's page of the open project; `files`: it opens on its documents. */
  page?: ((files: boolean) => ReactNode) | null;
  /** Today's list. */
  list?: (() => ReactNode) | null;
  /** The app asked for a tab that only today's page has (Members, Memory): a new number each time. */
  asked?: number | null;
}

/** The last tab that was asked for and shown: coming back to the page later does not open it again. */
let shown: number | null = null;

export function PeopleInApp({ lang, project, projectId, onProject, onOpenRecording, onChanged, tries = false, texts = false, pages = false, version, menu = [], onRequest, page, list, asked = null }: PeopleInAppProps) {
  const { w } = wordsOf(lang);
  const changed = useRef(onChanged);
  changed.current = onChanged;
  const source = useMemo(() => serverSource(lang, { onChanged: () => changed.current(), tries, texts, pages }), [lang, tries, texts, pages]);
  /** Which of today's pages is open, and over which of ours: another project closes it. */
  const [today, setToday] = useState<{ over: string | null; files: boolean } | null>(null);
  const [seen, setSeen] = useState(shown);
  useEffect(() => { if (asked !== null) shown = asked; }, [asked]);
  if (asked !== null && asked !== seen) {
    setSeen(asked);
    setToday({ over: projectId, files: false });
  } else if (today && today.over !== projectId) setToday(null);

  const draw = projectId === null ? list : page && (() => page(!!today?.files));
  if (today && today.over === projectId && draw) {
    return (
      <div className="el-people-today" lang={lang} dir={lang === "en" ? "ltr" : "rtl"}>
        <div><Button icon={Icons.ChevronStartIcon} directional onClick={() => setToday(null)}>{project ? w("backTo", { name: shortName(project.name) }) : w("title")}</Button></div>
        {draw()}
      </div>
    );
  }

  const more: Omit<Parameters<typeof Menu>[0], "items"> = { label: w("more"), button: { variant: "quiet", icon: Icons.MoreIcon } };
  const listItems: MenuItem[] = [
    ...(onRequest ? [{ label: w("requestFiles"), icon: Icons.RequestFilesIcon, onPick: onRequest }] : []),
    ...(list ? [{ label: w("archivedShared"), icon: Icons.ArchiveIcon, onPick: () => setToday({ over: null, files: false }) }] : []),
  ];
  const personItems: MenuItem[] = [
    ...(page ? [{ label: w("everything"), icon: Icons.FolderIcon, onPick: () => setToday({ over: projectId, files: false }) }] : []),
    ...(onRequest ? [{ label: w("requestFiles"), icon: Icons.RequestFilesIcon, onPick: onRequest }] : []),
    ...menu.map((item, i) => ({ ...item, icon: item.icon as IconType | undefined, separator: i === 0 })),
  ];
  return (
    <People lang={lang} source={source} at={projectId} onAt={onProject} version={version} onOpenRecording={onOpenRecording}
      // A document is read in the project's Files, where it can be taken out too.
      onOpenFile={page ? () => setToday({ over: projectId, files: true }) : undefined}
      listMenu={listItems.length > 0 && <Menu {...more} items={listItems} />} personMenu={personItems.length > 0 && <Menu {...more} items={personItems} />} />
  );
}
