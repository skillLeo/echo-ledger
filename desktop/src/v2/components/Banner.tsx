import type { ReactNode } from "react";
import { Button, Icon, type IconType } from "./Button";
import { CloseIcon } from "./icons";
import { lineDir, t } from "../../i18n";

/**
 * A message at the top of a page that stays until it is answered or closed: one sentence, at most one action. A sentence
 * keeps the window's direction in Urdu even when it starts with a Latin name ("EchoLedger کے لیے…").
 */
export function Banner({ icon, children, action, onClose, closeLabel = t("Close"), tone = "info", testId, live = true }: {
  icon?: IconType;
  children: ReactNode;
  action?: ReactNode;
  onClose?: () => void;
  closeLabel?: string;
  tone?: "info" | "warning" | "danger";
  testId?: string;
  /** false: not a live region, for a line whose changes are spoken by the page itself (or not at all). */
  live?: boolean;
}) {
  return (
    <div className={`el-banner el-banner--${tone}`} role={live ? (tone === "info" ? "status" : "alert") : undefined} data-testid={testId}>
      {icon && <span className="el-banner__icon"><Icon icon={icon} /></span>}
      <span className="el-banner__text" dir={typeof children === "string" ? lineDir(children) : "auto"}>{children}</span>
      {action}
      {onClose && <Button size="sm" variant="quiet" icon={CloseIcon} aria-label={closeLabel} onClick={onClose} />}
    </div>
  );
}
