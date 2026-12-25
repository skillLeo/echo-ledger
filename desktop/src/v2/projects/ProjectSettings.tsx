// A project's Settings in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN 3): its name, one line on what it
// is and its colour (the mark's preview follows as they change); keeping its recordings forever and its filing rules,
// moved here from Recordings; and Delete. Its icon is one of the contract's 30 from the shared icon list (LABELS.md
// LB5/LB6), or none for its initials. Every word is the window's language; the project's name and description are its own.
import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import { api, errorMessage, type ClientFolder } from "../../lib/ipc";
import { t, useLanguage } from "../../i18n";
import { Banner, Button, Card, Icons, TextField } from "../components";
import { ProjectIcon } from "./ProjectIcon";
import { colorOf, serverKeepsLooks, type ColorToken } from "./looks";
import { COLOR_TOKENS } from "../../lib/projectColours";
import { PRESET_ORDER, dataColourWords } from "../../lib/dataColours";
import { IconPicker } from "../labels/IconPicker";
import { PROJECT_ICONS } from "../labels/labelIcons";

/** The 8 colours, in the label picker's order (red to pink), each with its name in the window's language. */
export function pickableColours(): readonly { value: ColorToken; label: string }[] {
  const words = dataColourWords();
  return PRESET_ORDER.filter((c): c is ColorToken => (COLOR_TOKENS as readonly string[]).includes(c)).map((value) => ({ value, label: words[value] }));
}
export const NAME_MAX = 120;
export const DESCRIPTION_MAX = 140;

/** The 8 colours as one choice (arrow keys move it), each a swatch with the project's mark (its icon, or its initials). */
export function ColourChoice({ name, value, onChange, icon = null }: { name: string; value: ColorToken; onChange: (value: ColorToken) => void; icon?: string | null }) {
  useLanguage();
  const colours = pickableColours();
  const at = Math.max(0, colours.findIndex((c) => c.value === value));
  const keyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
    const rtl = getComputedStyle(e.currentTarget).direction === "rtl";
    const step = e.key === "ArrowDown" || e.key === (rtl ? "ArrowLeft" : "ArrowRight") ? 1 : e.key === "ArrowUp" || e.key === (rtl ? "ArrowRight" : "ArrowLeft") ? -1 : 0;
    if (!step) return;
    e.preventDefault();
    const next = (at + step + colours.length) % colours.length;
    onChange(colours[next].value);
    e.currentTarget.querySelectorAll<HTMLElement>('[role="radio"]')[next]?.focus();
  };
  return (
    <div className="el-pv2-colours" role="radiogroup" aria-label={t("Colour")} onKeyDown={keyDown}>
      {colours.map((c, i) => (
        <button key={c.value} type="button" role="radio" className="el-pv2-colours__item" aria-checked={c.value === value} aria-label={c.label} title={c.label}
          tabIndex={i === at ? 0 : -1} onClick={() => onChange(c.value)}>
          <ProjectIcon project={{ name, color_token: c.value, icon }} size="md" />
        </button>
      ))}
    </div>
  );
}

export type ProjectSettingsProps = {
  project: Pick<ClientFolder, "id" | "name"> & Partial<Pick<ClientFolder, "description" | "color_token" | "avatar" | "icon">>;
  /** Keep this project's recordings forever (once the server says it). */
  keepForever?: ReactNode;
  /** Its filing rules (a server with projects in folders). */
  rules?: ReactNode;
  onProjectChanged?: (change: Partial<ClientFolder> & { id: string }) => void;
  /** Delete project… (the Projects page's dialog). */
  onDelete?: (() => void) | null;
  /** Archive, or Unarchive when `archived` (projects_v2, since 2.0.0-ai). */
  onArchive?: (() => void) | null;
  archived?: boolean;
  say: (text: string) => void;
};

export function ProjectSettings({ project, keepForever, rules, onProjectChanged, onDelete, onArchive, archived = false, say }: ProjectSettingsProps) {
  useLanguage();
  // The colour and the line only where the server keeps them (2.0.0-cd sends color_token with every project): an older
  // one drops both without a word, so neither is offered there (looks.ts serverKeepsLooks).
  const looks = serverKeepsLooks([project]);
  const saved = { name: project.name, description: project.description ?? "", colour: colorOf(project), icon: project.icon ?? null };
  const [name, setName] = useState(saved.name);
  const [description, setDescription] = useState(saved.description);
  const [colour, setColour] = useState<ColorToken>(saved.colour);
  // An icon projects don't take (or this app doesn't know) is kept as it is (its initials show) unless another is chosen.
  const [icon, setIcon] = useState<string | null>(saved.icon);
  const [iconQuery, setIconQuery] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [nameError, setNameError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Another change from elsewhere (a rename from the menu, another window): the form follows the project. Its colour
  // too: one never chosen is the name's, so it moves with a rename.
  useEffect(() => setName(project.name), [project.name]);
  useEffect(() => setDescription(project.description ?? ""), [project.description]);
  useEffect(() => setColour(saved.colour), [saved.colour]);
  useEffect(() => setIcon(saved.icon), [saved.icon]);
  const changed = name.trim() !== saved.name || (looks && (description.trim() !== saved.description.trim() || colour !== saved.colour || icon !== saved.icon));

  const save = async (e: FormEvent) => {
    e.preventDefault();
    if (!name.trim()) {
      setNameError(t("Give the project a name."));
      return;
    }
    setNameError(null);
    setError(null);
    setBusy(true);
    const patch: Partial<ClientFolder> = {};
    if (name.trim() !== saved.name) patch.name = name.trim();
    if (looks && description.trim() !== saved.description.trim()) patch.description = description.trim() || null;
    if (looks && colour !== saved.colour) patch.color_token = colour;
    if (looks && icon !== saved.icon) patch.icon = icon;
    try {
      const next = (await api.updateClient(project.id, patch)).data;
      // Only what the server answered is shown, never what was sent: a value it didn't keep is not said as saved.
      onProjectChanged?.({ ...next, id: project.id });
      const dropped = (["description", "color_token"] as const).some((key) => key in patch && !(next && key in next));
      if (dropped) setError(t("This server didn't keep the colour or the line. Ask the person who runs it to update."));
      else say(t("Saved"));
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="el-workspace-tab el-pv2-settings">
      <section className="el-group" aria-labelledby="el-pv2-settings-project">
        <h2 className="el-caption el-body-strong el-group__title" id="el-pv2-settings-project">{t("Project")}</h2>
        <Card className="el-form">
          {error && <Banner tone="danger" icon={Icons.ErrorIcon} onClose={() => setError(null)}>{error}</Banner>}
          <form className="el-form" onSubmit={(e) => void save(e)} noValidate>
            <div className="el-pv2-settings__looks">
              <ProjectIcon project={{ name: name.trim() || project.name, avatar: project.avatar, color_token: colour, icon }} size="lg" />
              {looks && <ColourChoice name={name.trim() || project.name} value={colour} onChange={setColour} icon={icon} />}
            </div>
            {looks && (
              <IconPicker value={icon} onChange={setIcon} query={iconQuery} onQuery={setIconQuery} only={PROJECT_ICONS}
                none={<ProjectIcon project={{ name: name.trim() || project.name, avatar: project.avatar, color_token: colour }} />} />
            )}
            <TextField label={t("Name")} value={name} maxLength={NAME_MAX} dir="auto" error={nameError ?? undefined} onChange={(e) => { setName(e.target.value); setNameError(null); }} />
            {looks && (
              <TextField label={t("What is this project?")} hint={t("One line, if you like.")} value={description} maxLength={DESCRIPTION_MAX} dir="auto"
                onChange={(e) => setDescription(e.target.value)} />
            )}
            <span><Button type="submit" variant="primary" disabled={!changed} loading={busy} loadingLabel={t("Saving…")}>{t("Save changes")}</Button></span>
          </form>
        </Card>
      </section>
      {keepForever}
      {rules}
      {onArchive && (
        <section className="el-group" aria-labelledby="el-pv2-settings-archive">
          <h2 className="el-caption el-body-strong el-group__title" id="el-pv2-settings-archive">{archived ? t("Unarchive") : t("Archive")}</h2>
          <Card className="el-form">
            <p className="el-secondary">{archived ? t("It goes back to Projects with its folders.") : t("It leaves Projects with its folders, and nothing in it changes. Its recordings stay in the Library.")}</p>
            <span><Button onClick={onArchive}>{archived ? t("Unarchive") : t("Archive")}</Button></span>
          </Card>
        </section>
      )}
      {onDelete && (
        <section className="el-group" aria-labelledby="el-pv2-settings-delete">
          <h2 className="el-caption el-body-strong el-group__title" id="el-pv2-settings-delete">{t("Delete")}</h2>
          <Card className="el-form">
            <p className="el-secondary">{t("Its recordings go to the Inbox, so nothing is lost.")} {t("Its files, brief, notes, memory and filing rules are deleted with it.")}</p>
            <span><Button variant="danger" icon={Icons.TrashIcon} onClick={onDelete}>{t("Delete project…")}</Button></span>
          </Card>
        </section>
      )}
    </div>
  );
}
