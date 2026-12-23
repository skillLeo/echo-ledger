// The panels of the places other than the Library and Projects (PLAN_NAV_3_LEVELS §3): Live's parts, Ask's new
// question and its projects, Activity's All · Needs you · Done, and Settings' groups with a search. Each opens its
// page; the panel is only where the place's views are chosen (never the same thing at two levels). Every word is the
// window's language (D-3, D-255); a project's name is its own.
import type { LivePart } from "../live/LiveV2";
import { useLiveTranslate } from "../live/offered";
import type { AppStatus } from "../../lib/ipc";
import { useId, useState, type ReactNode } from "react";
import { Icon, Icons, SearchField } from "../components";
import type { IconType } from "../components/Button";
import { GOAL_GROUPS, entryOf, groupOf, sectionFor } from "../settings/groups";
import { searchSettings } from "../../lib/settingsIndex";
import { SETTINGS, titleV2, type SettingEntry } from "../../lib/settingsRegistry";
import { useStorageSummary, type StorageSummary } from "../../lib/storage";
import { lineDir, t } from "../../i18n";
import { spokenParts } from "./NavRail";

/**
 * `mark`: the words of a dot at its end (Setup & health's "needs setup", DES-07), said with its name. `sub`: a line under
 * the name (Storage's use), tinted by its tone (the icon stays as it is), read as the row's description. The line on
 * screen is drawn by the stylesheet from a copy readers skip, and the words they hear are out of sight: the row's own
 * on-screen words stay just its name, so its name says all it shows (WCAG 2.5.3, label in name).
 */
function Row({ icon, label, current, onClick, end, strong, mark, sub }: {
  icon?: IconType; label: string; current?: boolean; onClick: () => void; end?: ReactNode; strong?: boolean; mark?: string; sub?: StorageSummary | null;
}) {
  const subId = useId();
  const name = <span className="el-nav-item__label" dir="auto">{label}</span>;
  const tone = sub?.tone ? ` el-storage-value--${sub.tone}` : "";
  return (
    <li>
      <button type="button" className={`el-nav-item el-nav-item--row${sub ? " el-nav-item--two-lines" : ""}`} aria-current={current ? "page" : undefined}
        aria-label={mark ? spokenParts([label, mark]) : sub ? label : undefined} aria-describedby={sub ? subId : undefined} onClick={onClick}>
        {icon && <Icon icon={icon} />}
        {sub ? (
          <span className="el-nav-item__text">
            {name}
            <span id={subId} className={`el-nav-item__sub el-caption el-visually-hidden${tone}`} dir={lineDir(sub.text)}>{sub.text}</span>
            <span className={`el-nav-item__line el-caption${tone}`} data-line={sub.text} dir={lineDir(sub.text)} aria-hidden="true" />
          </span>
        ) : name}
        {end !== undefined && end !== null && <>{" "}<span className={`el-nav-item__count el-caption el-num${strong ? " el-nav-item__count--strong" : " el-nav-item__count--quiet"}`}>{end}</span></>}
        {mark && <span className="el-nav-item__mark" aria-hidden="true" />}
      </button>
    </li>
  );
}
/** Storage's row, with what is used and how long recordings are kept under its name (read here, kept up to date). */
function StorageRow(props: { icon: IconType; label: string; current: boolean; onClick: () => void }) {
  return <Row {...props} sub={useStorageSummary()} />;
}
const Group = ({ title, children }: { title?: string; children: ReactNode }) => (
  <section className="el-nav-section" aria-label={title}>
    {title && <h3 className="el-nav-section__title el-caption el-panel__group-title">{title}</h3>}
    <ul className="el-nav-list" aria-label={title}>{children}</ul>
  </section>
);

/**
 * Live: Live Assist, Live Translate, Dictation and Captions on the Live page. Auto-record is the page's one line (UX-10),
 * by that one name; the panel doesn't say it again.
 */
export function LivePanel({ onPart, current, translate = true }: {
  onPart: (part: LivePart) => void; current?: LivePart | null;
  /** Live lists Live Translate (useLiveTranslate): its row too. */
  translate?: boolean;
}) {
  return (
    <>
      <Group>
        <Row icon={Icons.WaveIcon} label={t("Overview")} current={current === "overview"} onClick={() => onPart("overview")} />
      </Group>
      <Group title={t("During a call")}>
        {translate && <Row icon={Icons.LanguagesIcon} label={t("Live Translate")} current={current === "translate"} onClick={() => onPart("translate")} />}
        <Row icon={Icons.KeyboardIcon} label={t("Dictation")} current={current === "dictation"} onClick={() => onPart("dictation")} />
        <Row icon={Icons.CaptionsIcon} label={t("Captions")} current={current === "captions"} onClick={() => onPart("captions")} />
      </Group>
    </>
  );
}

/** Live's panel as Live lists its tools: Live Translate where the Live page lists it. */
export function LivePanelFor({ status, ...rest }: { status: Pick<AppStatus, "platform" | "plan">; onPart: (part: LivePart) => void; current?: LivePart | null }) {
  const { shown } = useLiveTranslate(status);
  return <LivePanel {...rest} translate={shown} />;
}

/** Ask: a new question (across every project), or one about a project. */
export function AskPanel({ projects, current, onAsk }: { projects: readonly { id: string; name: string }[]; current: string | null; onAsk: (projectId: string | null) => void }) {
  const [find, setFind] = useState("");
  const q = find.trim().toLowerCase();
  const shown = q ? projects.filter((p) => p.name.toLowerCase().includes(q)) : projects;
  return (
    <>
      <Group>
        <Row icon={Icons.PlusIcon} label={t("New question")} current={current === null} onClick={() => onAsk(null)} />
      </Group>
      {projects.length > 0 && (
        <Group title={t("About a project")}>
          {projects.length > 10 && <li><SearchField label={t("Search projects")} value={find} onChange={setFind} className="el-panel__search" /></li>}
          {shown.map((p) => <Row key={p.id} icon={Icons.FolderIcon} label={p.name} current={current === p.id} onClick={() => onAsk(p.id)} />)}
        </Group>
      )}
    </>
  );
}

export type ActivityShow = "all" | "needs" | "done";
/** Activity: everything, what needs the person, what is done. */
export function ActivityPanel({ show, needs, onShow }: { show: ActivityShow; needs: number; onShow: (show: ActivityShow) => void }) {
  return (
    <Group title={t("Activity")}>
      <Row icon={Icons.BellIcon} label={t("All")} current={show === "all"} onClick={() => onShow("all")} />
      <Row icon={Icons.ErrorIcon} label={t("Needs you")} current={show === "needs"} onClick={() => onShow("needs")} end={needs || null} strong />
      <Row icon={Icons.CheckIcon} label={t("Done")} current={show === "done"} onClick={() => onShow("done")} />
    </Group>
  );
}

/**
 * Where a match is, under its name (BA-05): its path, as Settings' own search says it, and the section on its page, so
 * two settings of one name are told apart ("Microphone" on Microphone & audio, and under its Permissions). Drawn as
 * Storage's line is and said as the row's description; none for a page at the top.
 */
function whereOf(entry: SettingEntry, path: string): StorageSummary | null {
  const where = [path, entry.section ? t(entry.section) : ""].filter(Boolean).join(" › ");
  return where ? { text: where, tone: "" } : null;
}

/**
 * Settings: a search over every setting (two letters or more: the matches, each opening its group's page scrolled to
 * it, with where it is under its name), else its groups; a group opens its page, with all its sections (UX-11: two levels, no inner list). Setup &
 * health is one of them when its page is on (`setup`), with the rail's dot when something needs setting up (DES-07).
 */
export function SettingsPanel({ current, onOpen, available, setup }: {
  current: string | null; onOpen: (id: string) => void; available: (entry: SettingEntry) => boolean; setup?: { attention: boolean };
}) {
  const [find, setFind] = useState("");
  const answer = find.trim().length >= 2 ? searchSettings(find, available) : null;
  const here = current ? groupOf(current) : null;
  const groups = GOAL_GROUPS.filter((g) => g.ids.some((id) => (id === "setup_health" ? !!setup : SETTINGS.some((e) => e.id === id && available(e)))));
  return (
    <>
      <SearchField label={t("Search settings")} value={find} onChange={setFind} className="el-panel__search" />
      {answer ? (
        <Group title={t("Matches")}>
          {answer.settings.slice(0, 12).map((r) => <Row key={r.entry.id} label={titleV2(r.entry)} sub={whereOf(r.entry, r.breadcrumb)} onClick={() => onOpen(sectionFor(r.entry))} />)}
          {answer.settings.length === 0 && <li className="el-caption el-secondary el-panel__none">{t("No setting matches")}</li>}
        </Group>
      ) : (
        <Group>
          {/* A group's English title is its id; its words are said in the window's language (desktop Urdu, D3). */}
          {groups.map((g) => g.title === "Storage"
            ? <StorageRow key={g.title} icon={g.icon} label={t(g.title)} current={here?.title === g.title} onClick={() => onOpen(entryOf(g))} />
            : <Row key={g.title} icon={g.icon} label={t(g.title)} current={here?.title === g.title} onClick={() => onOpen(entryOf(g))}
              mark={g.ids.includes("setup_health") && setup?.attention ? t("needs setup") : undefined} />)}
        </Group>
      )}
    </>
  );
}
