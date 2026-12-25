// A project's Settings in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN 3): its name, one line on what it
// is and its colour (the mark's preview follows as they change); keeping its recordings forever and its filing rules,
// moved here from Recordings; and Delete. The 30 icons come with the shared icon list (LABELS.md LB5). Every word is
// the window's language; the project's name and description are its own.
import { useEffect, useState, type FormEvent, type ReactNode } from "react";
import { api, errorMessage, type ClientFolder } from "../../lib/ipc";
import { t, useLanguage } from "../../i18n";
import { Banner, Button, Card, Icons, TextField } from "../components";
import { ProjectIcon } from "./ProjectIcon";
import { colorOf, serverKeepsLooks, type ColorToken } from "./looks";
import { drawnAs, type DrawnColour } from "../../lib/projectColours";

/**
 * The colours offered: the 6 the app draws (lib/projectColours), so no two choices look the same; a project with one of
 * the other two keeps it until another is picked.
 */
export const PICKABLE_COLOURS: readonly { value: DrawnColour; label: string }[] = [
  { value: "teal", label: "Teal" }, { value: "blue", label: "Blue" }, { value: "green", label: "Green" },
  { value: "amber", label: "Amber" }, { value: "red", label: "Red" }, { value: "pink", label: "Pink" },
];
export const NAME_MAX = 120;
export const DESCRIPTION_MAX = 140;

/** The swatch a colour is drawn as (lib/projectColours). */
export const shownAs = drawnAs;

/** The 6 colours as one choice (arrow keys move it), each a swatch with the project's initials. */
export function ColourChoice({ name, value, onChange }: { name: string; value: ColorToken; onChange: (value: ColorToken) => void }) {
  const at = Math.max(0, PICKABLE_COLOURS.findIndex((c) => c.value === shownAs(value)));
  const keyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
    const rtl = getComputedStyle(e.currentTarget).direction === "rtl";
    const step = e.key === "ArrowDown" || e.key === (rtl ? "ArrowLeft" : "ArrowRight") ? 1 : e.key === "ArrowUp" || e.key === (rtl ? "ArrowRight" : "ArrowLeft") ? -1 : 0;
    if (!step) return;
    e.preventDefault();
    const next = (at + step + PICKABLE_COLOURS.length) % PICKABLE_COLOURS.length;
    onChange(PICKABLE_COLOURS[next].value);
    e.currentTarget.querySelectorAll<HTMLElement>('[role="radio"]')[next]?.focus();
  };
  return (
    <div className="el-pv2-colours" role="radiogroup" aria-label={t("Colour")} onKeyDown={keyDown}>
      {PICKABLE_COLOURS.map((c, i) => (
        <button key={c.value} type="button" role="radio" className="el-pv2-colours__item" aria-checked={c.value === shownAs(value)} aria-label={t(c.label)} title={t(c.label)}
          tabIndex={i === at ? 0 : -1} onClick={() => onChange(c.value)}>
          <ProjectIcon project={{ name, color_token: c.value }} size="md" />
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
  const saved = { name: project.name, description: project.description ?? "", colour: colorOf(project) };
  const [name, setName] = useState(saved.name);
  const [description, setDescription] = useState(saved.description);
  const [colour, setColour] = useState<ColorToken>(saved.colour);
  const [error, setError] = useState<string | null>(null);
  const [nameError, setNameError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Another change from elsewhere (a rename from the menu, another window): the form follows the project. Its colour
  // too: one never chosen is the name's, so it moves with a rename.
  useEffect(() => setName(project.name), [project.name]);
  useEffect(() => setDescription(project.description ?? ""), [project.description]);
  useEffect(() => setColour(saved.colour), [saved.colour]);
  const changed = name.trim() !== saved.name || (looks && (description.trim() !== saved.description.trim() || colour !== saved.colour));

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
              <ProjectIcon project={{ name: name.trim() || project.name, avatar: project.avatar, color_token: colour }} size="lg" />
              {looks && <ColourChoice name={name.trim() || project.name} value={colour} onChange={setColour} />}
            </div>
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
