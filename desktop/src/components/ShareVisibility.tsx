// Screen-share visibility per window (Rust `privacy::share`). With `ca_privacy_v2` (CA-A4) four windows have one Private
// switch each, the same on the window and in Settings: the main window, the recording controls, the captions and the
// Live Assist card. In a call all four are private unless the person makes one visible, until that window closes or the
// call ends. Private: a lock, a dashed border and "Private · only you can see this"; visible: an eye, a solid border and
// "Visible · others can see this…". Without the flag the card's and the captions' badge and Settings' rows are as
// before. The switch and the line say what the system reads back, never only the saved choice.
import { useEffect, useState } from "react";
import { api, errorMessage, listenTo, type HideFor, type PinnedWindow, type PrivacyStatus, type ShareLineKind, type ShareWindows, type WindowShareState, type WindowShareView } from "../lib/ipc";
import { language, t } from "../i18n";
import { whenParts } from "../lib/format";
import { LucideCircleDashedIcon, LucideEyeIcon, LucideLockIcon, LucideSquareFilledIcon } from "./Icons";

/** "Custom…": 1 minute to 7 days (privacy::share::CUSTOM_*). */
export const CUSTOM_MAX_MINUTES = 7 * 24 * 60;
export const CUSTOM_RANGE = "Choose between 1 minute and 7 days.";
export const CUSTOM_UNITS = [["minutes", 1], ["hours", 60], ["days", 1440]] as const;
export type CustomUnit = (typeof CUSTOM_UNITS)[number][0];
/** Each unit in the window's language (its key stays the value sent). */
export const UNIT_WORDS: Record<CustomUnit, string> = {
  get minutes() { return t("minutes"); },
  get hours() { return t("hours"); },
  get days() { return t("days"); },
};

/** The durations the list offers now, in order (pure): "Until this call ends" only while a call is detected. */
export function hideChoices(callDetected: boolean): { choice: HideFor | null; label: string }[] {
  return [
    ...(callDetected ? [{ choice: { kind: "call_ends" } as HideFor, label: t("Until this call ends") }] : []),
    { choice: { kind: "minutes15" }, label: t("15 min") },
    { choice: { kind: "hour1" }, label: t("1 hour") },
    { choice: { kind: "tomorrow" }, label: t("Until tomorrow") },
    { choice: { kind: "until_off" }, label: t("Until I turn it off") },
    { choice: null, label: t("Custom…") },
  ];
}

/** "Custom…" in minutes, or null outside 1 minute to 7 days (pure). */
export function customMinutes(amount: number, unit: CustomUnit): number | null {
  const per = CUSTOM_UNITS.find(([u]) => u === unit)?.[1] ?? 1;
  const minutes = Math.round(amount * per);
  return Number.isFinite(minutes) && minutes >= 1 && minutes <= CUSTOM_MAX_MINUTES ? minutes : null;
}

/** The duration list under "Hide from screen shares"; Custom… opens its own amount and unit. */
export function HideDurations({ callDetected, onChosen }: { callDetected: boolean; onChosen?: () => void }) {
  const [custom, setCustom] = useState(false);
  const [amount, setAmount] = useState("30");
  const [unit, setUnit] = useState<CustomUnit>("minutes");
  const [problem, setProblem] = useState<string | null>(null);
  const hide = (choice: HideFor) => {
    setProblem(null);
    void api.privacyMainHide(choice).then(() => onChosen?.()).catch((e) => setProblem(errorMessage(e)));
  };
  const hideCustom = () => {
    const minutes = customMinutes(Number(amount), unit);
    if (minutes === null) return setProblem(t(CUSTOM_RANGE));
    hide({ kind: "custom", minutes });
  };
  return (
    <div className="share-durations" role="menu" aria-label={t("Hide from screen shares")} data-hit data-testid="share-durations">
      {hideChoices(callDetected).map(({ choice, label }) => (
        <button key={label} type="button" role="menuitem" className="btn compact ghost" aria-expanded={choice ? undefined : custom}
          onClick={() => (choice ? hide(choice) : setCustom((c) => !c))}>{label}</button>
      ))}
      {custom && (
        <div className="share-custom" data-testid="share-custom">
          <input type="number" min={1} aria-label={t("How long")} value={amount} onChange={(e) => setAmount(e.target.value)} />
          <select aria-label={t("Unit")} value={unit} onChange={(e) => setUnit(e.target.value as CustomUnit)}>
            {CUSTOM_UNITS.map(([u]) => <option dir="auto" key={u} value={u}>{UNIT_WORDS[u]}</option>)}
          </select>
          <button type="button" className="btn compact" onClick={hideCustom}>{t("Hide")}</button>
        </div>
      )}
      {problem && <p className="privacy-line warning" role="alert">{problem}</p>}
    </div>
  );
}

/** A button that opens the duration list ("Hide from screen shares", or "Hide ▸" on the notice). */
export function HideFromSharesButton({ callDetected, label = t("Hide from screen shares"), onChosen }: { callDetected: boolean; label?: string; onChosen?: () => void }) {
  const [open, setOpen] = useState(false);
  return (
    <span className="share-hide">
      <button type="button" className="btn compact" aria-expanded={open} aria-haspopup="menu" onClick={() => setOpen((o) => !o)}>{label}</button>
      {open && <HideDurations callDetected={callDetected} onChosen={() => { setOpen(false); onChosen?.(); }} />}
    </span>
  );
}

/** What screen shares see of a window, said alone, without its line beside it (pure). "Hidden" and "Shown" only while the
 * core is sure (its line is "private" or "visible"); else its own words, or short ones where they are a long sentence. */
export function shareWords(view: Pick<WindowShareView, "line" | "lineWords">): string {
  switch (view.line) {
    case "private": return t("Hidden from screen shares");
    case "visible": return t("Shown in screen shares");
    case "may_show":
    case "could_not_hide": return t("May show in screen shares");
    default: return t(view.lineWords);
  }
}

/**
 * What the main window's row says (pure): shown, or hidden and until when. In English the core's words ("until 14:30",
 * "until you show it"); in another language one whole sentence for each kind of "until", the day and time from
 * whenParts (the core's phrase is English). With `view` (the new design) the time is said only while the system says
 * that the window is hidden: the saved choice alone promises nothing.
 */
export function mainShareValue(status: Pick<PrivacyStatus, "mainHide" | "mainHiddenUntil"> | null, now: Date = new Date(), view: Pick<WindowShareView, "line" | "lineWords"> | null = null): string {
  if (view && !(view.line === "private" && status?.mainHide)) return shareWords(view);
  if (!status?.mainHide) return t("Shown in screen shares");
  if (language() === "en") return status.mainHiddenUntil ? t("Hidden :until", { until: status.mainHiddenUntil }) : t("Hidden from screen shares");
  const until = status.mainHide.until;
  switch (until.kind) {
    case "until_off": return t("Hidden until you show it");
    case "until_quit": return t("Hidden until you quit EchoLedger");
    case "call_ends": return t("Hidden until this call ends");
    case "at": {
      const at = new Date(until.at_ms);
      const parts = whenParts(at.toISOString(), now);
      if (!parts) return t("Hidden from screen shares");
      if (parts.today) return t("Hidden until :time", { time: parts.time });
      const tomorrow = new Date(now);
      tomorrow.setDate(now.getDate() + 1);
      if (at.toDateString() === tomorrow.toDateString()) return t("Hidden until tomorrow :time", { time: parts.time });
      return t("Hidden until :day :time", { day: parts.day, time: parts.time });
    }
    default: return t("Hidden from screen shares");
  }
}

/** The classic Settings: the main window shown, with Hide from screen shares, or hidden with Show now (the new design's is
 * v2/settings/pages/MainHideControl.tsx). */
export function MainShareControl({ status }: { status: PrivacyStatus | null }) {
  const [problem, setProblem] = useState<string | null>(null);
  if (!status) return null;
  if (status.mainHide) {
    return (
      <>
        <button type="button" className="btn compact" onClick={() => void api.privacyMainShow().catch((e) => setProblem(errorMessage(e)))}>{t("Show now")}</button>
        {problem && <span className="privacy-line warning" role="alert">{problem}</span>}
      </>
    );
  }
  return <HideFromSharesButton callDetected={!!status.callDetected} />;
}

/** One of the four windows' real state, read back from the system and again on every privacy change (a toggle, a call
 * starting or ending). `which`: null for the window asking about itself. */
export function useWindowShare(which: PinnedWindow | null): [WindowShareView | null, (v: WindowShareView) => void] {
  const [view, setView] = useState<WindowShareView | null>(null);
  useEffect(() => {
    let alive = true;
    const read = () => void api.privacyWindowShare(which).then((v) => alive && setView(v)).catch(() => undefined);
    read();
    const unlisten = listenTo("privacy:changed", read);
    return () => {
      alive = false;
      unlisten.then((f) => f()).catch(() => undefined);
    };
  }, [which]);
  return [view, setView];
}

/**
 * What the pages' honest lines say (V23-11): "legacy" without `ca_privacy_v2`; with it, "private" while the account's
 * "Private during calls" is on, "shown" while it is off.
 */
export type PrivacyMode = "legacy" | "private" | "shown";
export function privacyModeOf(view: WindowShareView | null | undefined): PrivacyMode {
  if (!view?.toggle) return "legacy";
  return view.accountPrivate === false ? "shown" : "private";
}
export function usePrivacyMode(): PrivacyMode {
  const [view] = useWindowShare("main");
  return privacyModeOf(view);
}

/** The four windows in screen shares now, with `ca_privacy_v2` (the pill's More, V23-11); none without it. */
export function useShareWindows(): ShareWindows | null {
  const [windows, setWindows] = useState<ShareWindows | null>(null);
  useEffect(() => {
    let alive = true;
    const read = () => void api.privacyShareWindows().then((w) => alive && setWindows(w)).catch(() => undefined);
    read();
    const offs = [listenTo("privacy:changed", read), listenTo("app:status", read)];
    return () => {
      alive = false;
      offs.forEach((off) => void off.then((f) => f()).catch(() => undefined));
    };
  }, []);
  return windows;
}

/** Whether `ca_privacy_v2` is on (CA-A4), as the core says it: the main window offers its own toggle only then. */
export function usePrivacyV2(): boolean {
  const [view] = useWindowShare("main");
  return !!view?.toggle;
}

/** The line's tone (pure): green while EchoLedger keeps the window private, the warning colour while it is visible or
 * where EchoLedger detects or measured that it can't cover it, red when its flag did not hold (CA-A4). */
export function lineTone(line: ShareLineKind): "private" | "caution" | "visible" | "failed" {
  if (line === "private") return "private";
  if (line === "visible") return "visible";
  if (line === "could_not_hide") return "failed";
  return "caution";
}

/** The window's frame (pure): dashed while private, solid while visible; none before the first read. */
export function frameOf(view: Pick<WindowShareView, "shown"> | null): "hidden" | "shown" | null {
  return view ? (view.shown ? "shown" : "hidden") : null;
}

/** One of the four windows' toggle: its state read back, and a press that makes it visible or private again. */
export function useShareToggle(which: PinnedWindow | null): { view: WindowShareView | null; setView: (v: WindowShareView) => void; toggle: () => void; problem: string | null } {
  const [view, setView] = useWindowShare(which);
  const [problem, setProblem] = useState<string | null>(null);
  const toggle = () => {
    if (!view) return;
    setProblem(null);
    void api.privacyWindowShareSet(!view.shown, which).then(setView).catch((e) => setProblem(errorMessage(e)));
  };
  return { view, setView, toggle, problem };
}

/** The label every toggle has (CA-A4), for screen readers: a switch, on while the window is hidden. */
export const TOGGLE_LABEL = "Hide this window from screen shares";

/** The icon beside [shareWords]: the lock only while the core is sure, the others as on the floating windows' badge. */
const WORDS_ICON: Partial<Record<ShareLineKind, typeof LucideLockIcon>> = { private: LucideLockIcon, not_checked: LucideCircleDashedIcon, black_box: LucideSquareFilledIcon };

/** `PrivacyToggle` (CA-A4), the same on every window and in Settings: a lock and "Private", or an eye and "Visible". A
 * real switch (`role="switch"`, on while private); its tip says what a press does. `compact`: the lock alone (the pill).
 * `whole`: what is seen and where ("Shown in screen shares"), on its own in the title row; "Visible" alone reads as a
 * warning about the recordings. There no line stands beside it, so it says what the core knows, never only the choice
 * ([shareWords]). A hit region (`data-hit`), so it stays clickable in a click-through window. */
export function ShareToggle({ view, onToggle, compact = false, whole = false, testId = "share-toggle", hit = true }: {
  view: WindowShareView; onToggle: () => void; compact?: boolean; whole?: boolean; testId?: string;
  /** A hit region (default); false while its toolbar is hidden, so the window lets the click through. */
  hit?: boolean;
}) {
  const hidden = !view.shown;
  const locked = whole ? view.line === "private" : hidden;
  const Icon = (whole && WORDS_ICON[view.line]) || (locked ? LucideLockIcon : LucideEyeIcon);
  const word = whole ? shareWords(view) : hidden ? t("Private") : t("Visible");
  // Not sure: the tip has the core's whole sentence, the word may be a short one for it.
  const tip = whole && !locked && view.line !== "visible" ? t(view.lineWords) : word;
  return (
    <button type="button" role="switch" aria-checked={hidden} className={`share-toggle share-toggle--${locked ? "private" : "visible"}${compact ? " share-toggle--compact" : ""}`}
      data-hit={hit || undefined} data-testid={testId} data-tone={lineTone(view.line)} aria-label={t(TOGGLE_LABEL)} title={`${tip} · ${t(view.switchLabel)}`} onClick={onToggle}>
      <Icon size={13} />
      {!compact && <span className="share-toggle-label" aria-hidden="true">{word}</span>}
    </button>
  );
}

/** The quiet line at the foot of the window: what screen shares and recordings see of it now, in the window's language
 * (CA-A4's words, from the core). A Mac never checked has the button that runs Share Check. */
export function ShareLine({ view, className = "", hideChange = false }: { view: WindowShareView; className?: string; hideChange?: boolean }) {
  const tone = lineTone(view.line);
  return (
    <p className={`share-line share-line--${tone} ${className}`.trim()} data-testid="share-line" role="status">
      <span className="share-line-dot" aria-hidden="true" />
      {/* With a reason the line says it short ("Private · Set for your account · Change"), so it fits the captions' line. */}
      <span>{view.reasonWords && view.line === "private" ? t("Private") : t(view.lineWords)}</span>
      {view.line === "not_checked" && (
        <button type="button" className="share-line-action" data-hit onClick={() => void api.privacyOpenCheck().catch(() => undefined)}>{t("Run Share Check")}</button>
      )}
      {/* V23-11: why it is private when the person didn't choose it here: the account's switch (with Change, which
          opens Settings at it), or a screen picture being taken. */}
      {view.reasonWords && (
        <span className="share-line-reason" data-testid="share-line-reason">
          <span aria-hidden="true"> · </span>{t(view.reasonWords)}
          {view.reason === "account" && !hideChange && (
            <>
              <span aria-hidden="true"> · </span>
              <button type="button" className="share-line-action" data-hit onClick={() => void api.privacyOpenShareSettings().catch(() => undefined)}>{t("Change")}</button>
            </>
          )}
        </span>
      )}
    </p>
  );
}

/** The toggle on the window itself (the card's and the captions' header, the pill): with `ca_privacy_v2` the switch
 * ([ShareToggle]); without it the badge and its menu as before ([LegacyShareBadge]). */
export function WindowShareBadge({ compact = false }: { compact?: boolean }) {
  const { view, setView, toggle, problem } = useShareToggle(null);
  if (!view || !view.toggle) return null;
  if (!view.v2) return <LegacyShareBadge view={view} onChange={setView} />;
  return (
    <span className="window-share" data-hit>
      <ShareToggle view={view} onToggle={toggle} compact={compact} testId="window-share-badge" />
      {problem && <span className="privacy-line warning" role="alert">{problem}</span>}
    </span>
  );
}

/** The badge's short word (the full sentence is its label). Without `ca_privacy_v2`. */
export const SHORT: Record<WindowShareState, string> = {
  get hidden() { return t("Hidden"); },
  get shown() { return t("Shown"); },
  get black_box() { return t("Black box"); },
  get could_not_hide() { return t("Couldn't hide"); },
  get not_open() { return t("Hidden"); },
};

/** Without `ca_privacy_v2`: the card's and the captions' badge as before 2.1, what the system reads back; a click opens
 * the window's own switch. A hit region (`data-hit`), so it stays clickable in a click-through window. */
export function LegacyShareBadge({ view, onChange, compact = true }: { view: WindowShareView; onChange: (v: WindowShareView) => void; compact?: boolean }) {
  const [open, setOpen] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const flip = () => {
    setProblem(null);
    void api.privacyWindowShareSet(!view.shown).then((v) => { onChange(v); setOpen(false); }).catch((e) => setProblem(errorMessage(e)));
  };
  return (
    <span className="window-share" data-hit>
      <button type="button" className={`window-share-badge ${view.state}`} data-testid="window-share-badge" data-hit aria-label={t(view.badge)} title={t(view.badge)}
        aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        <span aria-hidden="true">{view.state === "hidden" || view.state === "not_open" ? "◐" : view.state === "shown" ? "◉" : view.state === "black_box" ? "■" : "!"}</span>
        {!compact || view.state === "could_not_hide" ? <span className="window-share-label">{view.state === "could_not_hide" ? t(view.badge) : SHORT[view.state]}</span> : null}
      </button>
      {open && (
        <span className="window-share-menu" role="menu" data-hit>
          <span className="window-share-now">{t(view.badge)}</span>
          <button type="button" role="menuitem" className="btn compact" onClick={flip}>{t(view.switchLabel)}</button>
          {problem && <span className="privacy-line warning" role="alert">{problem}</span>}
        </span>
      )}
    </span>
  );
}

/** Without `ca_privacy_v2`: where showing the card or the captions is done, on that window's own badge. */
export const SHOW_FROM_BADGE: Partial<Record<PinnedWindow, string>> = {
  get card() { return t("Show it from the card's own menu"); },
  get captions() { return t("Show them from the captions' own menu"); },
};

/** The card's or the captions' state in a row's value (FIX-01): what the system reads back for it. */
export function pinnedValue(view: Pick<WindowShareView, "state"> | null): string {
  switch (view?.state) {
    case "shown": return t("Shown");
    case "black_box": return t("Black box");
    case "could_not_hide": return t("Couldn't be hidden");
    default: return t("Hidden");
  }
}

/** Settings: one of the four windows' toggle and line, the same as on the window (with `ca_privacy_v2`; without it the
 * card's and the captions' state as before, hidden again from here only). */
export function PinnedShareControl({ which }: { which: PinnedWindow }) {
  const { view, toggle, problem } = useShareToggle(which);
  if (!view) return null;
  if (!view.v2) {
    return (
      <>
        <span className={`window-share-badge ${view.state}`} data-testid={`window-share-${which}`}>{t(view.badge)}</span>
        {view.shown
          ? <button type="button" className="btn compact" onClick={toggle}>{t(view.switchLabel)}</button>
          : <span className="set-value">{SHOW_FROM_BADGE[which]}</span>}
        {problem && <span className="privacy-line warning" role="alert">{problem}</span>}
      </>
    );
  }
  return (
    <>
      <ShareLine view={view} className="set-value" />
      <ShareToggle view={view} onToggle={toggle} testId={`share-toggle-${which}`} />
      {problem && <span className="privacy-line warning" role="alert">{problem}</span>}
    </>
  );
}
