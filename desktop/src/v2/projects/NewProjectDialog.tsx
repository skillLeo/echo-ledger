// New project in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN 4): its name, its icon and colour (the
// mark's preview follows the name as it is typed: its initials on the colour the name gives it, until an icon or a colour
// is picked; the icons are Settings' own), one line on what it is, and the calls to file into it from a contact. Create project always looks ready: Enter or the button
// with no name says so under the field. Every word is the window's language; what is typed is the person's own.
import { useState, type FormEvent, type KeyboardEvent } from "react";
import { t, useLanguage } from "../../i18n";
import { Button, Dialog, TextField } from "../components";
import { ProjectIcon } from "./ProjectIcon";
import { ColourChoice, DESCRIPTION_MAX, NAME_MAX } from "./ProjectSettings";
import { defaultColorToken, type ColorToken } from "./looks";
import { IconPicker } from "../labels/IconPicker";
import { PROJECT_ICONS } from "../labels/labelIcons";

export type NewProject = {
  name: string;
  description: string | null;
  /** Picked by the person; null keeps the default (the one the name gives, which then follows a rename). */
  colorToken: ColorToken | null;
  /** One of the projects' icons, or null for its initials. */
  icon: string | null;
  /** A contact's number or email whose calls go into the project by themselves (a filing rule), or null. */
  autoFileFrom: string | null;
};

export function NewProjectDialogV2({ rules = false, looks = false, onSubmit, onClose }: {
  /** Filing rules exist on this server: the Auto-file field shows. */
  rules?: boolean;
  /** The server keeps a project's colour and line (2.0.0-cd, looks.ts serverKeepsLooks): only then are they offered. */
  looks?: boolean;
  onSubmit: (project: NewProject) => Promise<boolean>;
  onClose: () => void;
}) {
  useLanguage();
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [picked, setPicked] = useState<ColorToken | null>(null);
  const [icon, setIcon] = useState<string | null>(null);
  const [iconQuery, setIconQuery] = useState("");
  const [from, setFrom] = useState("");
  const [nameError, setNameError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const shownName = name.trim() || t("New project");
  const colour = picked ?? defaultColorToken(name.trim() || "");

  const submit = async (e?: FormEvent | KeyboardEvent) => {
    e?.preventDefault();
    if (busy) return;
    if (!name.trim()) {
      setNameError(t("Give the project a name."));
      return;
    }
    setBusy(true);
    const ok = await onSubmit({
      name: name.trim(), description: looks ? description.trim() || null : null, colorToken: looks ? picked : null, icon: looks ? icon : null, autoFileFrom: rules ? from.trim() || null : null,
    });
    if (!ok) setBusy(false);
  };

  return (
    <Dialog open title={t("New project")} description={t("A project keeps its calls, files, a brief and notes together, and Ask answers from all of them.")}
      onClose={() => { if (!busy) onClose(); }}
      actions={<>
        <Button disabled={busy} onClick={onClose}>{t("Cancel")}</Button>
        <Button variant="primary" loading={busy} loadingLabel={t("Saving…")} onClick={() => void submit()}>{t("Create project")}</Button>
      </>}>
      {/* Enter in any field creates it, as the button does (a form with several fields has no Enter of its own). */}
      <form className="el-form el-pv2-new" noValidate onSubmit={(e) => void submit(e)}
        onKeyDown={(e) => { if (e.key === "Enter" && e.target instanceof HTMLInputElement && !e.nativeEvent.isComposing) void submit(e); }}>
        <TextField label={t("Name")} value={name} maxLength={NAME_MAX} dir="auto" autoFocus error={nameError ?? undefined}
          onChange={(e) => { setName(e.target.value); setNameError(null); }} />
        <div className="el-pv2-settings__looks">
          <ProjectIcon project={{ name: shownName, color_token: colour, icon }} size="lg" />
          {looks && <ColourChoice name={shownName} value={colour} onChange={setPicked} icon={icon} />}
        </div>
        {looks && (
          <IconPicker value={icon} onChange={setIcon} query={iconQuery} onQuery={setIconQuery} only={PROJECT_ICONS}
            none={<ProjectIcon project={{ name: shownName, color_token: colour }} />} />
        )}
        {looks && (
          <TextField label={t("What is this project?")} hint={t("One line, if you like.")} value={description} maxLength={DESCRIPTION_MAX} dir="auto"
            onChange={(e) => setDescription(e.target.value)} />
        )}
        {rules && (
          <TextField label={t("Auto-file calls from")} hint={t("A contact's number or email: their calls go into this project by themselves.")}
            value={from} placeholder="+92 300 1234567" dir="ltr" onChange={(e) => setFrom(e.target.value)} />
        )}
      </form>
    </Dialog>
  );
}
