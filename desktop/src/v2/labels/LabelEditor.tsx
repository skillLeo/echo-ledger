// The label editor (LABELS.md 3, flag labels_v2, contract 2.0.0-ce): one dialog to make a label and to change one. Its
// name (required, at most 30 characters, unique in any letter case), its colour (the 12 presets and grey, or a custom
// one, drawn with shades worked out for both themes) and its icon (the shared list, searched in English and Urdu, with
// Recent on top and No icon for a dot), with the chip as it will look above them. Enter saves. Every word is the
// window's language; the label's name is the person's own.
import { useRef, useState, type FormEvent } from "react";
import { t, useLanguage, lineDir } from "../../i18n";
import { DATA_COLOURS, PRESET_ORDER, dataColourName, dataColourWords, isStoredColour, type DataColour } from "../../lib/dataColours";
import type { ListItem } from "../../lib/ipc";
import { Banner, Button, ColourPicker, CustomLabelColours, Dialog, LabelChip, LabelDot, TextField } from "../components";
import { IconPicker } from "./IconPicker";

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
          <IconPicker value={icon} onChange={setIcon} query={query} onQuery={setQuery} none={<LabelDot name={t("No icon")} colour={colour} decorative />} />
        </form>
      </CustomLabelColours.Provider>
    </Dialog>
  );
}

/** The chip as rows will show it: the icon (or the dot) and the name, on the colour's fill. */
function LabelPreview({ name, colour, icon }: { name: string; colour: string; icon: string | null }) {
  return <LabelChip name={name} colour={colour} icon={icon} />;
}
