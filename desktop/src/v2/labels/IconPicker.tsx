// The icon picker of the shared label and project list (contract 2.0.0-ce "Icons and colours"): a search over the icons'
// names and English and Urdu words, then No icon and Recent, then the groups. A project's picker offers its 30 (2.0.0-cd)
// in their order, without groups or Recent, and No icon shows its initials. One tab stop; the arrow keys move between
// icons (left and right follow the reading direction), Home and End go to the first and last, and Enter or Space
// chooses. Left out while this app draws none of the list.
import { useId, useMemo, useRef, type KeyboardEvent, type ReactNode } from "react";
import { t, useLanguage } from "../../i18n";
import { Icon, SearchField } from "../components";
import { ICON_GROUPS, drawnIcons, iconGroupName, iconMatches, labelIcon, recentIcons, type LabelIconEntry } from "./labelIcons";

export type IconPickerProps = {
  value: string | null;
  onChange: (icon: string | null) => void;
  query: string;
  onQuery: (query: string) => void;
  /** What No icon shows: a label's dot, a project's initials. */
  none: ReactNode;
  /** Only these icons, in this order and without groups or Recent (a project's 30). */
  only?: readonly string[];
};

export function IconPicker({ value, onChange, query, onQuery, none, only }: IconPickerProps) {
  const drawn = useMemo(() => new Set(drawnIcons().map((i) => i.name)), []);
  const recent = useMemo(() => (only ? [] : recentIcons()), [only]);
  const grid = useRef<HTMLDivElement>(null);
  const labelId = useId();
  const lang = useLanguage();
  if (!drawn.size) return null;
  const searching = query.trim().length > 0;
  const byName = new Map(ICON_GROUPS.flatMap((g) => g.icons).map((i) => [i.name, i] as const));
  const offered = only
    ? only.map((n) => byName.get(n)).filter((i): i is LabelIconEntry => !!i && drawn.has(i.name))
    : ICON_GROUPS.flatMap((g) => g.icons).filter((i) => drawn.has(i.name));
  const sections: { title: string | null; icons: LabelIconEntry[] }[] = searching
    ? [{ title: t("Matches"), icons: offered.filter((i) => iconMatches(i, query)) }]
    : only
      ? [{ title: null, icons: offered }]
      : [
        ...(recent.length ? [{ title: t("Recent"), icons: recent.map((n) => byName.get(n)).filter((i): i is LabelIconEntry => !!i) }] : []),
        ...ICON_GROUPS.map((g) => ({ title: iconGroupName(g.name), icons: g.icons.filter((i) => drawn.has(i.name)) })).filter((s) => s.icons.length),
      ];
  // The choices in order: No icon first (not while searching), then each section's icons.
  const choices: (string | null)[] = [...(searching ? [] : [null]), ...sections.flatMap((s) => s.icons.map((i) => i.name))];
  const focusAt = Math.max(0, choices.indexOf(value));
  const move = (e: KeyboardEvent<HTMLButtonElement>, from: number) => {
    const rtl = getComputedStyle(e.currentTarget).direction === "rtl";
    const columns = Math.max(1, Math.round((grid.current?.querySelector<HTMLElement>(".el-icon-picker__icons")?.clientWidth ?? 0) / (e.currentTarget.offsetWidth || 1)));
    const to: Record<string, number> = {
      ArrowRight: rtl ? from - 1 : from + 1, ArrowLeft: rtl ? from + 1 : from - 1,
      ArrowDown: from + columns, ArrowUp: from - columns, Home: 0, End: choices.length - 1,
    };
    if (!(e.key in to)) return;
    e.preventDefault();
    const i = Math.min(choices.length - 1, Math.max(0, to[e.key]));
    grid.current?.querySelectorAll<HTMLButtonElement>("[data-choice]")[i]?.focus();
  };
  let index = 0;
  const choice = (name: string | null, label: string, body: ReactNode) => {
    const i = index++;
    const on = value === name;
    return (
      <button key={name ?? "none"} type="button" role="radio" aria-checked={on} aria-label={label} title={label} data-choice=""
        tabIndex={i === focusAt ? 0 : -1} className={`el-icon-picker__choice${name ? "" : " el-icon-picker__choice--none"}`}
        onClick={() => onChange(name)} onKeyDown={(e) => move(e, i)}>
        {body}
      </button>
    );
  };
  // An icon's name for screen readers and its tooltip: its first word in the window's language.
  const iconWords = (i: LabelIconEntry) => (lang === "ur" ? i.ur[0] : i.en[0]) || i.en[0] || i.name;
  const icons = (list: LabelIconEntry[]) => (
    <div className="el-icon-picker__icons">
      {list.map((i) => {
        const glyph = labelIcon(i.name);
        return glyph ? choice(i.name, iconWords(i), <Icon icon={glyph} />) : null;
      })}
    </div>
  );
  return (
    <div className="el-icon-picker">
      <span id={labelId} className="el-field__label">{t("Icon")}</span>
      <SearchField label={t("Search icons")} placeholder={t("Search icons")} value={query} onChange={onQuery} clearLabel={t("Clear search")} />
      <div className="el-icon-picker__grid" ref={grid} role="radiogroup" aria-labelledby={labelId}>
        {!searching && (
          <div className="el-icon-picker__icons el-icon-picker__icons--none">
            {choice(null, t("No icon"), <>{none}<span className="el-icon-picker__none-label">{t("No icon")}</span></>)}
          </div>
        )}
        {sections.map((s) => s.title === null
          ? <div key="all" className="el-icon-picker__group">{icons(s.icons)}</div>
          : (
            <section key={s.title} className="el-icon-picker__group" aria-label={s.title}>
              <h3 className="el-icon-picker__title el-caption">{s.title}</h3>
              {icons(s.icons)}
            </section>
          ))}
        {searching && !sections[0].icons.length && <p className="el-icon-picker__empty el-caption">{t("No icon matches")}</p>}
      </div>
    </div>
  );
}
