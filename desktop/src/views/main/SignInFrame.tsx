import { useId, type FormEvent, type ReactNode } from "react";
import { Wordmark } from "../../components/BrandMark";
import { ChevronDownIcon } from "../../components/ControlIcons";
import { t } from "../../i18n";

/**
 * What stands around the sign-in forms (SignInView, PairingView). On a page of their own they are a card in the middle
 * of the window, with the brand and a title. Inside the new design's setup (`inSetup`) they are part of its card, which
 * has the brand and "Sign in or create your account" already: no second brand, and a title of their own only where it
 * says something new (`ownTitle`).
 */
export function SignInFrame({ className, title, ownTitle = true, inSetup = false, onSubmit, children }: {
  className: "sign-in" | "pairing";
  title: string;
  ownTitle?: boolean;
  inSetup?: boolean;
  onSubmit: (e: FormEvent) => void;
  children: ReactNode;
}) {
  if (inSetup) {
    return (
      <form className={className} onSubmit={onSubmit} aria-label={title}>
        {ownTitle && <h2 className="page-title">{title}</h2>}
        {children}
      </form>
    );
  }
  return (
    <div style={{ display: "grid", placeItems: "center", height: "100%", padding: 24 }}>
      <form className={`card ${className}`} style={{ width: 440, maxWidth: "100%" }} onSubmit={onSubmit} aria-labelledby="sign-in-title">
        <Wordmark />
        <h1 id="sign-in-title" className="page-title">{title}</h1>
        {children}
      </form>
    </div>
  );
}

/** What few people need (another server, a name for this computer), under a button whose arrow turns when it is open. */
export function SignInAdvanced({ open, onToggle, children }: { open: boolean; onToggle: () => void; children: ReactNode }) {
  const id = useId();
  return (
    <div className="sign-in-advanced">
      <button type="button" className="btn text compact" aria-expanded={open} aria-controls={id} onClick={onToggle}>{t("Advanced")}<ChevronDownIcon size={14} /></button>
      {open && <div id={id} className="sign-in-advanced-body">{children}</div>}
    </div>
  );
}
