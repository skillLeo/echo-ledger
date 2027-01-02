// The rows every Settings page is made of (v1.7): one component per job, each carrying its registry id
// (`id="setting-{id}"`, so search can scroll to it and highlight it) and reading its title from the registry, so a title
// is never written twice. Sections are one container with a sentence-case header and an optional footer; rows show
// their state at the right; explanations go in the footer, never under a row.
import { useEffect, useId, useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { titleOf } from "../../lib/settingsRegistry";
import { reducedMotion } from "../../lib/motion";
import { LucideChevronRightIcon, LucideExternalLinkIcon, LucideXIcon } from "../../components/Icons";
import { confirmAction } from "../../lib/confirm";
import { lineDir, t } from "../../i18n";
import { revealInScroller } from "../../lib/revealInScroller";

/** The attributes that make a row a search target. */
export function rowAttrs(id: string): { id: string; "data-setting": string; tabIndex: number } {
  return { id: `setting-${id}`, "data-setting": id, tabIndex: -1 };
}

/** One section: an optional header, the rows in one container, and the footer lines under it. */
export function Section({ title, footer, children, className = "" }: { title?: string; footer?: ReactNode; children: ReactNode; className?: string }) {
  const headId = useId();
  return (
    <section className={`set-section ${className}`.trim()} aria-labelledby={title ? headId : undefined}>
      {title && <h3 id={headId} className="set-head">{title}</h3>}
      <div className="set-group">{children}</div>
      {footer && <div className="set-foot">{footer}</div>}
    </section>
  );
}

/** A neutral tag: a plan's name ("Pro") or a stage ("In review"), with no colour, glyph or capitals. */
export function Tag({ children, tone }: { children: ReactNode; tone?: "warning" | "success" }) {
  return <span className={`set-tag ${tone ?? ""}`.trim()}>{children}</span>;
}

/** A switch row: the whole row toggles. `locked` replaces the switch with the plan's tag and opens the upgrade flow. */
export function SwitchRow({ id, title = titleOf(id), on, onChange, disabled = false, locked = null, label }: {
  id: string;
  title?: string;
  on: boolean;
  onChange: (on: boolean) => void;
  disabled?: boolean;
  locked?: { tag: string; onOpen: () => void } | null;
  /** The switch's name when it differs from the title ("Auto-record WhatsApp"). */
  label?: string;
}) {
  if (locked) {
    return (
      <button type="button" className="set-row set-link" {...rowAttrs(id)} onClick={locked.onOpen} aria-label={`${title}, in ${locked.tag}`}>
        <span className="set-title">{title}</span>
        <span className="set-end"><Tag>{locked.tag}</Tag></span>
      </button>
    );
  }
  return (
    <div className={`set-row ${disabled ? "disabled" : ""}`.trim()} {...rowAttrs(id)}>
      <label className="set-hit" data-ptr={disabled ? "idle" : "click"}>
        <span className="set-title">{title}</span>
        <button type="button" className={`switch ${on ? "on" : ""}`} role="switch" aria-checked={on} aria-label={label ?? title} disabled={disabled}
          onClick={() => onChange(!on)} />
      </label>
    </div>
  );
}

/** A choice from a short list, as a select at the right (styled, with a drawn chevron). */
export function SelectRow<T extends string>({ id, title = titleOf(id), value, options, onChange, disabled = false, width }: {
  id: string;
  title?: string;
  value: T;
  options: readonly (readonly [T, string])[];
  onChange: (value: T) => void;
  disabled?: boolean;
  width?: number;
}) {
  const selectId = useId();
  return (
    <div className={`set-row ${disabled ? "disabled" : ""}`.trim()} {...rowAttrs(id)}>
      <label htmlFor={selectId} className="set-title">{title}</label>
      <select id={selectId} className="input set-select" style={width ? { width } : undefined} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value as T)}>
        {options.map(([v, text]) => <option dir="auto" key={v} value={v}>{text}</option>)}
      </select>
    </div>
  );
}

/** Two to four short options side by side: a radio group with one focus stop per option and arrow keys. */
export function SegmentedRow<T extends string>({ id, title = titleOf(id), value, options, onChange, disabled = false }: {
  id: string;
  title?: string;
  value: T;
  options: readonly (readonly [T, string])[];
  onChange: (value: T) => void;
  disabled?: boolean;
}) {
  const labelId = useId();
  const refs = useRef<(HTMLButtonElement | null)[]>([]);
  const index = Math.max(0, options.findIndex(([v]) => v === value));
  const move = (to: number) => {
    const next = (to + options.length) % options.length;
    onChange(options[next][0]);
    refs.current[next]?.focus();
  };
  return (
    <div className={`set-row ${disabled ? "disabled" : ""}`.trim()} {...rowAttrs(id)}>
      <span id={labelId} className="set-title">{title}</span>
      <span className="segmented set-segmented" role="radiogroup" aria-labelledby={labelId}>
        {options.map(([v, text], i) => (
          <button key={v} ref={(el) => { refs.current[i] = el; }} type="button" role="radio" aria-checked={v === value} tabIndex={i === index ? 0 : -1} disabled={disabled}
            onClick={() => onChange(v)}
            onKeyDown={(e) => {
              if (e.key === "ArrowRight" || e.key === "ArrowDown") { e.preventDefault(); move(i + 1); }
              if (e.key === "ArrowLeft" || e.key === "ArrowUp") { e.preventDefault(); move(i - 1); }
            }}>{text}</button>
        ))}
      </span>
    </div>
  );
}

/** One choice of a few, each on its own row with its help line under its name (After each call): native radios, so
 * the arrow keys move between them. The section's header names it; the group carries the name for screen readers. */
export function ChoiceListRow<T extends string>({ id, title = titleOf(id), value, options, onChange }: {
  id: string;
  title?: string;
  value: T;
  options: readonly { value: T; label: string; hint?: string }[];
  onChange: (value: T) => void;
}) {
  const name = useId();
  return (
    <fieldset className="set-choices" {...rowAttrs(id)}>
      <legend className="sr-only">{title}</legend>
      {options.map((o) => (
        <label key={o.value} className="set-row set-choice">
          <input type="radio" name={name} value={o.value} checked={o.value === value} onChange={() => onChange(o.value)}
            aria-labelledby={`${name}-${o.value}`} aria-describedby={o.hint ? `${name}-${o.value}-hint` : undefined} />
          <span className="set-main">
            <span className="set-title" id={`${name}-${o.value}`}>{o.label}</span>
            {o.hint && <span className="set-sub" id={`${name}-${o.value}-hint`}>{o.hint}</span>}
          </span>
        </label>
      ))}
    </fieldset>
  );
}

/** A value on a scale: the value at the right of the title, the slider under it. */
export function SliderRow({ id, title = titleOf(id), value, min, max, step, format, onChange }: {
  id: string;
  title?: string;
  value: number;
  min: number;
  max: number;
  step: number;
  format: (v: number) => string;
  onChange: (v: number) => void;
}) {
  const inputId = useId();
  return (
    <div className="set-row set-slider" {...rowAttrs(id)}>
      <span className="set-line"><label htmlFor={inputId} className="set-title">{title}</label><span className="set-value">{format(value)}</span></span>
      <input id={inputId} type="range" min={min} max={max} step={step} value={value} onChange={(e) => onChange(Number(e.target.value))} />
    </div>
  );
}

/** A row that opens a page, a sub-page or a website. The value is what it holds now; external links say so. */
export function LinkRow({ id, title = titleOf(id), value, onOpen, external = false, icon, chevron = false, disabled = false, label }: {
  id: string;
  title?: string;
  value?: ReactNode;
  onOpen: () => void;
  external?: boolean;
  icon?: ReactNode;
  chevron?: boolean;
  disabled?: boolean;
  label?: string;
}) {
  return (
    <button type="button" className={`set-row set-link ${icon ? "with-icon" : ""}`.trim()} {...rowAttrs(id)} onClick={onOpen} disabled={disabled}
      aria-label={label ?? (external ? `${title}, opens in browser` : undefined)}>
      {icon && <span className="set-icon" aria-hidden="true">{icon}</span>}
      <span className="set-title">{title}</span>
      <span className="set-end">
        {value !== undefined && value !== null && value !== "" && <span className="set-value">{value}</span>}
        {external && <LucideExternalLinkIcon size={18} className="set-trail set-ext" />}
        {chevron && !external && <LucideChevronRightIcon size={16} className="set-trail" />}
      </span>
    </button>
  );
}

/** A row that does something ("Lock now", "Copy diagnostics"): its title in the link colour, so it reads as an action
 * (D-090), with what it is doing now beside it (`status`: "Copied", the time left). A row with a value ("PIN · Not
 * set", "Promo code · Add") opens something: the text colour and a chevron. A row that opens in place has a chevron
 * that turns (`expanded`). */
export function ActionRow({ id, title = titleOf(id), value, status, onClick, disabled = false, label, expanded }: {
  id: string;
  title?: string;
  /** What it opens or sets: the row gets a chevron. */
  value?: ReactNode;
  /** Feedback while it stays an action ("Copied", "9:58 left"). */
  status?: ReactNode;
  onClick: () => void;
  disabled?: boolean;
  label?: string;
  /** A row that opens and closes what follows it in place: a chevron that turns, and `aria-expanded`. */
  expanded?: boolean;
}) {
  const disclosure = expanded !== undefined;
  const has = (node: ReactNode) => node !== undefined && node !== null && node !== "";
  const opens = has(value);
  const end = opens ? value : status;
  return (
    <button type="button" className={`set-row set-link ${disclosure || opens ? "" : "set-action"}`.trim()} {...rowAttrs(id)} onClick={onClick} disabled={disabled} aria-label={label} aria-expanded={disclosure ? expanded : undefined}>
      <span className="set-title">{title}</span>
      {(has(end) || disclosure || opens) && (
        <span className="set-end">
          {has(end) && <span className="set-value">{end}</span>}
          {disclosure && <LucideChevronRightIcon size={16} className={`set-trail disclosure ${expanded ? "open" : ""}`.trim()} />}
          {opens && !disclosure && <LucideChevronRightIcon size={16} className="set-trail" />}
        </span>
      )}
    </button>
  );
}

/** A destructive row: red title, no icon, and it always asks first (the caller's confirm). */
export function DestructiveRow({ id, title = titleOf(id), onClick, disabled = false }: { id: string; title?: string; onClick: () => void; disabled?: boolean }) {
  return (
    <button type="button" className="set-row set-link set-danger" {...rowAttrs(id)} onClick={onClick} disabled={disabled}>
      <span className="set-title">{title}</span>
    </button>
  );
}

/** A row that only tells: its title and value, with an optional control at the end ("Fix", "Copy"). */
export function InfoRow({ id, title = titleOf(id), value, children, tone }: {
  id: string;
  title?: string;
  value?: ReactNode;
  children?: ReactNode;
  tone?: "warning";
}) {
  return (
    <div className="set-row" {...rowAttrs(id)}>
      <span className="set-title">{title}</span>
      <span className="set-end">
        {value !== undefined && value !== null && value !== "" && <span className={`set-value ${tone ?? ""}`.trim()}>{value}</span>}
        {children}
      </span>
    </div>
  );
}

/** A thing in a list (a device, a call app, a rule, a receipt): its leading glyph, its name and a second line. */
export function EntityRow({ id, leading, title, sub, children, testId }: {
  id?: string;
  leading?: ReactNode;
  title: ReactNode;
  sub?: ReactNode;
  children?: ReactNode;
  testId?: string;
}) {
  return (
    <div className="set-row set-entity" {...(id ? rowAttrs(id) : {})} role="listitem" data-testid={testId}>
      {leading && <span className="set-icon" aria-hidden="true">{leading}</span>}
      <span className="set-main"><span className="set-title">{title}</span>{sub && <span className="set-sub">{sub}</span>}</span>
      {children && <span className="set-end">{children}</span>}
    </div>
  );
}

/** "Reset to defaults" at the end of a page: asks first, then resets only what that page holds. */
export function ResetRow({ page, onReset }: { page: string; onReset: () => void }) {
  return (
    <div className="set-reset">
      <button type="button" className="btn text" onClick={() => void confirmAction({ title: `Reset ${page} to defaults?`, confirm: "Reset" }).then((yes) => { if (yes) onReset(); })}>Reset to defaults</button>
    </div>
  );
}

/** The highlight a search result leaves on its row: the brand's soft fill and ring, until the next click or key, 8 s at
 * most, then a 500 ms fade (none with reduced motion). The row gets the focus, so a screen reader reads it once. */
export function highlightSetting(id: string, root: ParentNode = document): boolean {
  const el = root.querySelector<HTMLElement>(`#${CSS.escape(`setting-${id}`)}`);
  if (!el) return false;
  const reduced = reducedMotion();
  revealInScroller(el, "center", reduced ? "auto" : "smooth");
  el.focus?.({ preventScroll: true });
  document.querySelectorAll(".is-highlighted").forEach((other) => other.classList.remove("is-highlighted", "is-fading"));
  el.classList.add("is-highlighted");
  let done = false;
  const clear = () => {
    if (done) return;
    done = true;
    window.clearTimeout(timer);
    window.removeEventListener("pointerdown", clear, true);
    window.removeEventListener("keydown", clear, true);
    el.classList.add("is-fading");
    window.setTimeout(() => el.classList.remove("is-highlighted", "is-fading"), reduced ? 0 : 500);
  };
  const timer = window.setTimeout(clear, 8000);
  // The click or key that opened the result is still going; listen from the next one.
  window.setTimeout(() => {
    window.addEventListener("pointerdown", clear, true);
    window.addEventListener("keydown", clear, true);
  }, 0);
  return true;
}

/** A copy button: "Copy {what}", the icon turns into a tick for 2 s, and the page says "Copied". */
export function useCopied(): [string | null, (key: string, text: string) => Promise<void>] {
  const [copied, setCopied] = useState<string | null>(null);
  useEffect(() => {
    if (!copied) return;
    const timer = window.setTimeout(() => setCopied(null), 2000);
    return () => window.clearTimeout(timer);
  }, [copied]);
  const copy = async (key: string, text: string) => {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(key);
    } catch {
      setCopied(null);
    }
  };
  return [copied, copy];
}

/** A question before an action ("Are you sure?"), as an alert dialog: the title asks, one sentence says what follows,
 * the button repeats the verb; red only for what deletes, discards or signs out (`tone`). Keyboard and screen readers:
 * Cancel has the focus when it opens (the safe answer: Enter cancels and never presses the opener again), Tab stays
 * inside, Escape cancels and no window behind it hears it, and the focus goes back to the opener when it closes. */
export function ConfirmDialog({ title, body, cancel = t("Cancel"), confirm, onConfirm, onClose, busy = false, error = null, tone = "danger" }: {
  title: string;
  body?: ReactNode;
  cancel?: string;
  confirm: string;
  onConfirm: () => void;
  onClose: () => void;
  busy?: boolean;
  error?: string | null;
  /** "danger": deletes, discards or signs out (red); "primary" otherwise. */
  tone?: "danger" | "primary";
}) {
  const titleId = useId();
  const bodyId = useId();
  const box = useRef<HTMLDivElement | null>(null);
  const cancelRef = useRef<HTMLButtonElement | null>(null);
  const closeRef = useRef(onClose);
  closeRef.current = onClose;
  const busyRef = useRef(busy);
  busyRef.current = busy;
  // The focus moves in (Cancel) and goes back to what had it once the dialog closes.
  useLayoutEffect(() => {
    const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    cancelRef.current?.focus();
    return () => {
      if (opener?.isConnected) opener.focus();
    };
  }, []);
  // Escape and Tab are the dialog's: heard first (capture), and stopped there.
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") {
        e.preventDefault();
        e.stopImmediatePropagation();
        if (!busyRef.current) closeRef.current();
      } else if (e.key === "Tab") {
        const inside = Array.from(box.current?.querySelectorAll<HTMLElement>("button:not([disabled]), [href], input:not([disabled]), [tabindex]:not([tabindex='-1'])") ?? []);
        if (inside.length === 0) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        const at = inside.indexOf(document.activeElement as HTMLElement);
        const next = at === -1 ? 0 : (at + (e.shiftKey ? -1 : 1) + inside.length) % inside.length;
        inside[next].focus();
      }
    };
    window.addEventListener("keydown", onKey, true);
    return () => window.removeEventListener("keydown", onKey, true);
  }, []);
  // The new design has one kind of question window: its Dialog's frame, sizes and × (v2/components/Dialog).
  if (document.documentElement.dataset.design === "v2") {
    return createPortal(
      <div className="el-root el-embedded">
        <div className="el-scrim" onMouseDown={(e) => { if (e.target === e.currentTarget && !busy) onClose(); }}>
          <div ref={box} className="el-dialog" role="alertdialog" aria-modal="true" aria-labelledby={titleId} aria-describedby={body ? bodyId : undefined}>
            <div className="el-dialog__head">
              <div className="el-dialog__titles">
                <h2 id={titleId} className="el-title-s">{title}</h2>
                {body && <p id={bodyId} className="el-secondary" dir={lineDir(body)}>{body}</p>}
                {error && <p className="el-row__error" role="alert" dir={lineDir(error)}>{error}</p>}
              </div>
              <button type="button" className="el-button el-button--quiet el-button--icon" aria-label={t("Close")} onClick={onClose} disabled={busy}>
                <span className="el-icon" aria-hidden="true"><LucideXIcon /></span>
              </button>
            </div>
            <div className="el-dialog__actions">
              <button ref={cancelRef} type="button" className="el-button el-button--secondary" onClick={onClose} disabled={busy}><span>{cancel}</span></button>
              <button type="button" className={`el-button el-button--${tone}`} onClick={onConfirm} disabled={busy}><span>{confirm}</span></button>
            </div>
          </div>
        </div>
      </div>,
      document.body,
    );
  }
  return createPortal(
    <div className="sheet-backdrop" onMouseDown={(e) => { if (e.target === e.currentTarget && !busy) onClose(); }}>
      <div ref={box} className="sheet card confirm-sheet" role="alertdialog" aria-modal="true" aria-labelledby={titleId} aria-describedby={body ? bodyId : undefined}>
        <h2 id={titleId} className="sheet-title">{title}</h2>
        {body && <p id={bodyId}>{body}</p>}
        {error && <p className="small error-text" role="alert">{error}</p>}
        <div className="row sheet-actions">
          <span className="spacer" />
          <button ref={cancelRef} type="button" className="btn ghost" onClick={onClose} disabled={busy}>{cancel}</button>
          <button type="button" className={`btn ${tone === "danger" ? "danger solid" : "primary"}`} onClick={onConfirm} disabled={busy}>{confirm}</button>
        </div>
      </div>
    </div>,
    document.body,
  );
}
