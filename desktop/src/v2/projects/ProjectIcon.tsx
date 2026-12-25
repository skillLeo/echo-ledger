// A project's mark in the redesigned Projects (flag projects_v2): a rounded square in its colour with its icon, one of the
// contract's 30 from the shared icon list (labels/labelIcons.ts PROJECT_ICONS), or its initials when it has none or a
// name this app doesn't know (as the contract says). The icon and the initials take the colour's text shade (AA on its
// fill).
import { Icon } from "../components";
import { projectIcon } from "../labels/labelIcons";
import { colorOf, initialsOf, type ProjectLooks } from "./looks";

export function ProjectIcon({ project, size = "sm" }: { project: ProjectLooks; size?: "sm" | "md" | "lg" }) {
  const glyph = projectIcon(project.icon);
  return (
    <span className={`el-project-icon el-project-icon--${size} el-project-icon--${colorOf(project)}`} aria-hidden="true">
      {glyph ? <Icon icon={glyph} size={size} /> : <span className="el-project-icon__letters" dir="auto">{initialsOf(project)}</span>}
    </span>
  );
}
