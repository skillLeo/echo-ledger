import type { ReactNode } from "react";
import { Icon, type IconType } from "./Button";
import { CheckIcon } from "./icons";

/**
 * What a place shows with nothing in it, or when it could not load (`tone="error"`, announced at once): a quiet icon,
 * one title (none where another part of the page says it already), one sentence, at most one action (the one fix).
 */
export function EmptyState({ icon, title, body, points, action, tone = "empty" }: {
  icon?: IconType; title?: ReactNode; body?: ReactNode;
  /** What the place is for, in a few short lines (a first project's page), each with a check. */
  points?: readonly string[];
  action?: ReactNode; tone?: "empty" | "error";
}) {
  return (
    <section className={`el-empty${tone === "error" ? " el-empty--error" : ""}`} aria-label={typeof title === "string" ? title : undefined}
      role={tone === "error" ? "alert" : undefined}>
      {icon && <span className="el-empty__icon"><Icon icon={icon} size="lg" /></span>}
      {title && <h2 className="el-title-m">{title}</h2>}
      {body && <p className="el-empty__body" dir="auto">{body}</p>}
      {points && points.length > 0 && (
        <ul className="el-empty__points">
          {points.map((point) => <li key={point} dir="auto"><Icon icon={CheckIcon} />{point}</li>)}
        </ul>
      )}
      {action && <div className="el-empty__action">{action}</div>}
    </section>
  );
}
