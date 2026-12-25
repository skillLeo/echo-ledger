// A project's mark in the redesigned Projects (flag projects_v2): a rounded square in its colour with its initials. The
// contract's 30 icons are drawn once the shared icon list is in the app (LABELS.md LB5); until then, and for a name
// this app doesn't know, the initials (as the contract says).
import { drawnColourOf, initialsOf, type ProjectLooks } from "./looks";

export function ProjectIcon({ project, size = "sm" }: { project: ProjectLooks; size?: "sm" | "md" | "lg" }) {
  return (
    <span className={`el-project-icon el-project-icon--${size} el-project-icon--${drawnColourOf(project)}`} aria-hidden="true">
      <span className="el-project-icon__letters" dir="auto">{initialsOf(project)}</span>
    </span>
  );
}
