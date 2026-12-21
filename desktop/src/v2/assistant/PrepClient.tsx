// A client or boss meeting's own parts of Get ready (V23-22, CA-B2): "Who is it with?" (Client, Boss, Team: Client uses
// the existing client's way of helping, Boss and Team the boss's), and an optional project, whose brief and memory the
// call reads unless the person leaves them out. No step needs a project. The boxes and the rest are PrepForm's, which
// draws these for a client or boss meeting.
import { useId } from "react";
import { t } from "../../i18n";
import { Select, Toggle } from "../components";
import { WHO, type Who } from "./prep";

const WHO_WORDS: Record<Who, string> = { client: "Client", boss: "Boss", team: "Team" };

export function WhoChips({ who, onWho, disabled }: { who: Who; onWho: (who: Who) => void; disabled?: boolean }) {
  const id = useId();
  return (
    <div className="el-prep-who" role="radiogroup" aria-labelledby={id}>
      <span className="el-body-strong" id={id} dir="auto">{t("Who is it with?")}</span>
      {WHO.map((w) => (
        <button key={w} type="button" role="radio" aria-checked={who === w} className="el-chip" disabled={disabled} onClick={() => onWho(w)}>
          {t(WHO_WORDS[w])}
        </button>
      ))}
    </div>
  );
}

export function ProjectRow({ projects, projectId, useProject, onProject, onUseProject }: {
  projects: { id: string; name: string }[];
  projectId: string | null;
  useProject: boolean;
  onProject: (id: string | null) => void;
  onUseProject: (on: boolean) => void;
}) {
  if (projects.length === 0) return null;
  return (
    <div className="el-prep-project">
      <Select label={t("Project (optional)")} value={projectId ?? ""} onChange={(v) => onProject(v || null)}
        options={[{ value: "", label: t("No project") }, ...projects.map((p) => ({ value: p.id, label: p.name }))]} />
      {projectId && (
        <Toggle label={t("Use what EchoLedger knows about this project")} checked={useProject} onChange={onUseProject}
          hint={t("Its brief and the notes from past calls.")} />
      )}
    </div>
  );
}
