// A banner says one short sentence; what it means and how to fix it in full waits behind "Learn more" (Notices).
import { useId, useState, type ReactNode } from "react";
import { t } from "../i18n";

export function LearnMore({ children, label }: { children: ReactNode; label?: string }) {
  const [open, setOpen] = useState(false);
  const id = useId();
  return (
    <>
      <span id={id} className="banner-details small" hidden={!open} dir="auto">{children}</span>
      <button type="button" className="btn inline-link learn-more" aria-expanded={open} aria-controls={id} onClick={(e) => { e.stopPropagation(); setOpen((o) => !o); }}>
        {open ? t("Show less") : label ?? t("Learn more")}
      </button>
    </>
  );
}
