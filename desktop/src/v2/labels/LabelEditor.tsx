// The label editor (LABELS.md 3, flag labels_v2, contract 2.0.0-ce): one dialog to make a label and to change one. Its
// name (required, at most 30 characters, unique in any letter case), its colour (the 12 presets and grey, or a custom
// one, drawn with shades worked out for both themes) and its icon (the shared list, searched in English and Urdu, with
// Recent on top and No icon for a dot), with the chip as it will look above them. Enter saves. Every word is the
// window's language; the label's name is the person's own.
import { useMemo, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from "react";
import { t, useLanguage, lineDir } from "../../i18n";
import { DATA_COLOURS, PRESET_ORDER, dataColourName, dataColourWords, isStoredColour, type DataColour } from "../../lib/dataColours";
import type { ListItem } from "../../lib/ipc";
import { Banner, Button, ColourPicker, CustomLabelColours, Dialog, Icon, LabelChip, LabelDot, SearchField, TextField } from "../components";
import { ICON_GROUPS, drawnIcons, iconGroupName, iconMatches, labelIcon, recentIcons, type LabelIconEntry } from "./labelIcons";

/** The longest name a new name may be while labels_v2 is on (longer ones made before are kept as they are). */
export const LABEL_NAME_MAX = 30;

/** What the editor saves: the name (trimmed), the colour as the server stores it (#rrggbb, lower case), the icon or null. */
export type LabelFields = { name: string; color: string; icon: string | null };

/** The preset a new label starts with: the first in the picker's order (grey last) that no label has, else the least used. */
export function nextPreset(lists: readonly Pick<ListItem, "color">[]): DataColour {
  const offered = PRESET_ORDER.filter((c) => c !== "grey");
  const used = new Map<DataColour, number>(offered.map((c) => [c, 0]));
  for (const l of lists) {
    const name = dataColourName(l.color);
    if (name && used.has(name)) used.set(name, (used.get(name) ?? 0) + 1);
  }
  return offered.reduce((best, c) => ((used.get(c) ?? 0) < (used.get(best) ?? 0) ? c : best), offered[0]);
}

/** Under the name: empty, too long, a view's name, or another label's (any letter case; the label's own is fine). */
export function labelNameProblem(name: string, lists: readonly Pick<ListItem, "key" | "name">[], reserved: readonly string[], own: string | null): string | null {
  const clean = name.trim().replace(/\s+/g, " ");
  if (!clean) return t("Give the label a name.");
  // Only a new name is held to 30: an older, longer name may stay as it is.
  if ([...clean].length > LABEL_NAME_MAX && clean.toLowerCase() !== (own ?? "").toLowerCase()) return t("Use at most :n characters.", { n: LABEL_NAME_MAX });
  const key = clean.toLowerCase();
  if (key !== (own ?? "").toLowerCase()) {
    if (reserved.some((r) => r.trim().toLowerCase() === key)) return t(":name is one of the Library's views. Choose another name.", { name: clean });
    const taken = lists.find((l) => l.name.trim().toLowerCase() === key);
    if (taken) return t("You already have a label called :name.", { name: taken.name });
  }
  return null;
}

export type LabelEditorProps = {
  /** The label to change; none to make one. */
  label?: ListItem | null;
  /** A new label's name to start with (Create label “xyz” from the Labels list's search). */
  initialName?: string;
  /** The person's labels: the name's check and the next colour. */
  lists: readonly ListItem[];
  /** The Library views' names, refused as a label's. */
  reserved: readonly string[];
  onClose: () => void;
  /** Create or Save with a good name; a refusal (the server's words) shows in the dialog. */
  onSave: (fields: LabelFields) => Promise<void>;
};

const HEX = /^#?[0-9a-f]{6}$/i;

export function LabelEditor({ label = null, initialName = "", lists, reserved, onClose, onSave }: LabelEditorProps) {
  useLanguage();
  const editing = !!label;
  const startColour = label?.color && isStoredColour(label.color) ? label.color.toLowerCase() : DATA_COLOURS[nextPreset(lists)].toLowerCase();
  const [name, setName] = useState(label?.name ?? initialName);
  const [colour, setColour] = useState(startColour);
  const [customOpen, setCustomOpen] = useState(!dataColourName(startColour));
  const [code, setCode] = useState(dataColourName(startColour) ? "" : startColour.toUpperCase());
  // An icon this app doesn't draw yet is kept as it is (the chip shows the dot) unless another is chosen.
  const [icon, setIcon] = useState<string | null>(label?.icon ?? null);
  const [query, setQuery] = useState("");
  const [tried, setTried] = useState(false);
  const [refused, setRefused] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const field = useRef<HTMLInputElement>(null);
  const others = lists.filter((l) => l.key !== label?.key);
  const problem = labelNameProblem(name, others, reserved, label?.name ?? null);
  const preset = dataColourName(colour);
  const words = dataColourWords();
  const codeProblem = customOpen && code && !HEX.test(code.trim()) ? t("Type the colour as # and 6 digits or letters.") : null;

  const pickCode = (value: string) => {
    setCode(value);
    const clean = value.trim();
    if (HEX.test(clean)) setColour((clean.startsWith("#") ? clean : `#${clean}`).toLowerCase());
  };
  const submit = async (e?: FormEvent) => {
    e?.preventDefault();
    setTried(true);
    if (problem || codeProblem || busy) return;
    setBusy(true);
    setRefused(null);
    try {
      await onSave({ name: name.trim().replace(/\s+/g, " "), color: colour, icon });
    } catch (err) {
      setRefused(err instanceof Error ? err.message : String(err));
    } finally {
      setBusy(false);
    }
  };
  const shownName = name.trim() || t("Label name");
  const title = editing ? t("Edit label") : t("New label");
  return (
    <Dialog open title={title} onClose={onClose} initialFocus={field}
      actions={<>
        <Button onClick={onClose}>{t("Cancel")}</Button>
        <Button variant="primary" type="submit" form="el-label-editor" loading={busy} loadingLabel={t("Saving…")}>{editing ? t("Save") : t("Create")}</Button>
      </>}>
      <CustomLabelColours.Provider value>
        <form id="el-label-editor" className="el-label-editor" onSubmit={(e) => void submit(e)} noValidate>
          {refused && <Banner tone="danger">{refused}</Banner>}
          <div className="el-label-editor__preview" aria-label={t("Preview")} role="group">
            <LabelPreview name={shownName} colour={colour} icon={icon} />
          </div>
          <TextField ref={field} label={t("Name")} value={name} maxLength={label && [...label.name].length > LABEL_NAME_MAX ? [...label.name].length : LABEL_NAME_MAX}
            autoComplete="off" spellCheck={false} dir={name ? lineDir(name) : undefined}
            onChange={(e) => { setName(e.target.value); setRefused(null); }} error={(tried || name.trim()) && problem ? problem : undefined} />
          <ColourPicker<DataColour> label={t("Colour")} order={PRESET_ORDER} names={words} value={customOpen ? null : preset}
            onChange={(c) => { setColour(DATA_COLOURS[c].toLowerCase()); setCustomOpen(false); }}
            custom={{
              checked: customOpen, label: t("Custom colour"), colour: customOpen && isStoredColour(colour) ? colour : null,
              onPick: () => { setCustomOpen(true); if (!code) pickCode(colour.toUpperCase()); },
            }} />
          {customOpen && (
            <div className="el-label-editor__custom">
              <TextField label={t("Colour code")} value={code} dir="ltr" spellCheck={false} autoComplete="off" maxLength={7}
                hint={t("Shown with shades that read well in light and dark.")} error={codeProblem ?? undefined}
                onChange={(e) => pickCode(e.target.value)} />
              <input type="color" className="el-label-editor__well" aria-label={t("Pick a colour")} value={colour}
                onChange={(e) => pickCode(e.target.value.toUpperCase())} />
            </div>
          )}
          <IconPicker value={icon} onChange={setIcon} query={query} onQuery={setQuery} colour={colour} />
        </form>
      </CustomLabelColours.Provider>
    </Dialog>
  );
}

/** The chip as rows will show it: the icon (or the dot) and the name, on the colour's fill. */
function LabelPreview({ name, colour, icon }: { name: string; colour: string; icon: string | null }) {
  return <LabelChip name={name} colour={colour} icon={icon} />;
}

/**
 * The icon picker: a search over the icons' names and English and Urdu words, then No icon and Recent, then the
 * groups. One tab stop; the arrow keys move between icons (left and right follow the reading direction), Home and End
 * go to the first and last, and Enter or Space chooses. Left out while this app draws none of the list.
 */
function IconPicker({ value, onChange, query, onQuery, colour }: { value: string | null; onChange: (icon: string | null) => void; query: string; onQuery: (q: string) => void; colour: string }) {
  const drawn = useMemo(() => new Set(drawnIcons().map((i) => i.name)), []);
  const recent = useMemo(() => recentIcons(), []);
  const grid = useRef<HTMLDivElement>(null);
  const lang = useLanguage();
  if (!drawn.size) return null;
  const searching = query.trim().length > 0;
  const byName = new Map(ICON_GROUPS.flatMap((g) => g.icons).map((i) => [i.name, i] as const));
  const sections: { title: string; icons: LabelIconEntry[] }[] = searching
    ? [{ title: t("Matches"), icons: ICON_GROUPS.flatMap((g) => g.icons).filter((i) => drawn.has(i.name) && iconMatches(i, query)) }]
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
  return (
    <div className="el-icon-picker">
      <span id="el-icon-picker-label" className="el-field__label">{t("Icon")}</span>
      <SearchField label={t("Search icons")} placeholder={t("Search icons")} value={query} onChange={onQuery} clearLabel={t("Clear search")} />
      <div className="el-icon-picker__grid" ref={grid} role="radiogroup" aria-labelledby="el-icon-picker-label">
        {!searching && (
          <div className="el-icon-picker__icons el-icon-picker__icons--none">
            {choice(null, t("No icon"), <><LabelDot name={t("No icon")} colour={colour} decorative /><span className="el-icon-picker__none-label">{t("No icon")}</span></>)}
          </div>
        )}
        {sections.map((s) => (
          <section key={s.title} className="el-icon-picker__group" aria-label={s.title}>
            <h3 className="el-icon-picker__title el-caption">{s.title}</h3>
            <div className="el-icon-picker__icons">
              {s.icons.map((i) => {
                const glyph = labelIcon(i.name);
                return glyph ? choice(i.name, iconWords(i), <Icon icon={glyph} />) : null;
              })}
            </div>
          </section>
        ))}
        {searching && !sections[0].icons.length && <p className="el-icon-picker__empty el-caption">{t("No icon matches")}</p>}
      </div>
    </div>
  );
}
