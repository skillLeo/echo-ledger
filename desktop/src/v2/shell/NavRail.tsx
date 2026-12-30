// The three levels of navigation (PLAN_NAV_3_LEVELS §1–§3, §6): the rail of main places (72 px, an icon and a short
// name under it, always there; DES-01: 56 px items, the selected one's pill, a tooltip with its shortcut), the place's
// panel of views and collections (⊟ or ⌘\ hides it; in a small window it opens as a flyout from the rail and closes
// once something is chosen), and the page. The pieces are here; Shell puts them together with the app's state. The
// rail's and the panel head's words are the window's language (D-253); the keys read left to right in every language.
import { createContext, useContext, useEffect, useId, useMemo, useRef, useState, type ReactNode } from "react";
import { Button, Icon, Icons, Loading, ResizeEdge, SearchField, Skeleton } from "../components";
import type { IconType } from "../components/Button";
import { Menu, type MenuItem } from "../components/Menu";
import { useTip } from "../components/Tip";
import { DROP_ATTRIBUTE } from "../../lib/dragMove";
import { peopleNames, placeEnglish, placeText } from "../../lib/placeNames";
import { PROJECT_SORTS, projectOrder, useProjectSort } from "./projectSort";
import { FAILED_WORDS, railBadgeLabel } from "../../lib/badge";
import { isolate, isRtl, t, wordsIn, type Lang } from "../../i18n";
import { newNames } from "../../i18n/names";
import { overPage } from "../../lib/overPage";
import { ariaKeys } from "../actions/registry";

/** UX-03: the panel's width, dragged or set from the keyboard, from 200 to 360 px; let go below 160 px it closes. */
export const PANEL_MIN = 200;
export const PANEL_MAX = 360;
export const PANEL_CLOSE_BELOW = 160;
/** The usual width (the CSS's when none is set): 240 px with v21_panel_flyout, 260 px before it. */
export const panelDefault = (flyouts: boolean) => (flyouts ? 240 : 260);

/** Shows the place's panel, in a narrow window its flyout: sent by a page, or by the checks that measure it (scripts/). */
export const SHOW_PANEL_EVENT = "echoledger:show-panel";
/**
 * Something in the panel was chosen without a press on its row: a line of the row's menu, or the window that made a new
 * label. A panel that lies over the page closes then, as it does after a press on the row.
 */
const PANEL_CHOSEN_EVENT = "echoledger:panel-chosen";
export const panelChosen = () => void window.dispatchEvent(new Event(PANEL_CHOSEN_EVENT));

/** The rail's places, in their order (⌘1…⌘6); Home is the logo's, Record the round button's. */
export type Place = "library" | "projects" | "live" | "coach" | "ask" | "activity" | "settings";
/** The rail's places in order: Coach (Live Assist, the interview and meeting coach) between Live and Ask. */
export const RAIL_PLACES: readonly Place[] = ["library", "projects", "live", "coach", "ask", "activity", "settings"];
/** The places ⌘1…⌘6 reach, as they always have: Coach has no number of its own. */
export const KEYED_PLACES: readonly Place[] = ["library", "projects", "live", "ask", "activity", "settings"];
/** With the Call Assistant's names (`ca_names`, D1): Library, Projects, Assistant, Ask, Tools, Activity, Settings. */
export const NAMED_RAIL_PLACES: readonly Place[] = ["library", "projects", "coach", "ask", "live", "activity", "settings"];
/** …and ⌘1…⌘6: the Assistant on ⌘3; Settings keeps ⌘, (its own key everywhere). */
export const NAMED_KEYED_PLACES: readonly Place[] = ["library", "projects", "coach", "ask", "live", "activity"];
/** The rail's places in order now. */
export const railPlaces = (): readonly Place[] => (newNames() ? NAMED_RAIL_PLACES : RAIL_PLACES);
/** The places ⌘1…⌘6 reach now. */
export const keyedPlaces = (): readonly Place[] => (newNames() ? NAMED_KEYED_PLACES : KEYED_PLACES);
/**
 * An item of the rail a person can move or hide (contract 2.0.0-cg): a place, or Help. Record, Settings and the account
 * are locked and drawn as before.
 */
export type RailEntry = Place | "help";
/** An item's name in the window's language: a place's, or Help. */
export const entryName = (entry: RailEntry): string => (entry === "help" ? t("Help") : placeName(entry));
/** A place's name in the window's language (the rail, its tooltips, More's menu, the panel's head). */
export const placeName = (place: Place): string => nameIn(place);
function nameIn(place: Place, lang?: Lang): string {
  const { t } = wordsIn(lang);
  switch (place) {
    case "library": return t("Library");
    case "projects": return lang === "en" ? placeEnglish("name") : placeText("name");
    case "live": return newNames() ? t("Tools") : t("Live");
    case "coach": return t("Coach");
    case "ask": return t("Ask");
    case "activity": return t("Activity");
    case "settings": return t("Settings");
  }
}
/** The places ⌘1…⌘6 reach, in the keys' own order, as one line for the lists of keys (Help, Settings). */
export const keyedPlaceNames = (lang?: Lang): string => keyedPlaces().map((place) => nameIn(place, lang)).join(wordsIn(lang).t("shell_context.separator"));
/** An item's name under its icon in the rail: its own, or a shorter one where that does not fit. */
export const railName = (entry: RailEntry): string => (entry === "projects" ? placeText("rail") : entryName(entry));
/** A name read out in parts ("Activity, 3, something failed"), joined as the window's language joins them. */
export const spokenParts = (parts: readonly (string | null | undefined | false)[]) => parts.filter(Boolean).join(t("shell_context.separator"));
/** "something failed", in the window's language. */
const failedWords = () => t(FAILED_WORDS);
/** A shortcut inside words: left to right in every language (⌘1, never 1⌘ after Urdu). */
const keysIn = (keys: string) => (isRtl() ? isolate(keys) : keys);

const MAC = typeof navigator !== "undefined" && /Mac|iPhone|iPad/.test(navigator.platform);
/** ⌘\ (Ctrl+\ on Windows): the panel's own key, hiding or closing it. */
const PANEL_KEYS = `${MAC ? "⌘" : "Ctrl+"}\\`;
/** ⌘1 on a Mac, Ctrl+1 elsewhere. */
export const placeKey = (place: Place) => (keyedPlaces().includes(place) ? `${MAC ? "⌘" : "Ctrl+"}${keyedPlaces().indexOf(place) + 1}` : undefined);
const placeShortcut = (place: Place) => (keyedPlaces().includes(place)
  ? [`⌘${keyedPlaces().indexOf(place) + 1}`, `Ctrl+${keyedPlaces().indexOf(place) + 1}`].map(ariaKeys).join(" ") : undefined);
/** What assistive tools hear for a place whose short name says less than it is: Coach is Live Assist. */
export const placeSpokenName = (place: Place): string | undefined => (place === "coach" ? t("Live Assist, interview and meeting coach") : undefined);

/**
 * One place in the rail: its icon (with the selected place's pill behind it), its short name under it, and a number
 * badge (Activity's, the only one) or a dot (Live's red while recording, Settings' when setup needs something). Its
 * tooltip, after 500 ms or on keyboard focus, gives the name and the shortcut ("Library ⌘1").
 */
export function RailItem({ icon, label, name: spoken, whole = label, current, onClick, count, countTone, dot, dotLabel, dotKind, shortcut, keys, expanded, place, fresh = false, locked }: {
  icon: IconType; label: string;
  /** The name for its tooltip, where the one under the icon is a shorter one ("People" for "People & projects"). */
  whole?: string;
  /** What assistive tools hear in place of the short name (Coach: "Live Assist, interview and meeting coach"). */
  name?: string; current: boolean; onClick: (e: React.MouseEvent<HTMLButtonElement>) => void; count?: number; dot?: boolean; dotLabel?: string;
  /** The number's colour: red only when something failed (UX-08); the accent otherwise. */
  countTone?: "accent" | "danger";
  /** Live's dot is red (a call is recorded); Settings' is amber when something needs setting up, as "Needs setup" is
   * (DES-07); the others are the accent. */
  dotKind?: "live" | "attention";
  /** Its flyout is open (a narrow window); left out where there is none. */
  expanded?: boolean;
  place?: RailEntry;
  /** For the tooltip and assistive tools: "⌘1" and "Meta+1 Control+1". */
  shortcut?: string; keys?: string;
  /** New in the sidebar since the person last looked (2.0.0-cg `new`): the accent's dot, "new" in its name, once. */
  fresh?: boolean;
  /** Customize mode (2.0.0-cg): it can't be moved or hidden, said in these words ("always at the bottom"), a lock drawn. */
  locked?: string;
}) {
  // Red says something failed: so do the name and the tooltip (UX-08), as colour alone can't.
  const failed = !!count && countTone === "danger";
  const called = spoken ?? whole;
  // The New dot only where no other dot or number is (Live's red, Settings' amber, Activity's count say more).
  const isNew = fresh && !count && !dot;
  const name = count ? spokenParts([called, String(count), failed && failedWords()]) : dot && dotLabel ? spokenParts([called, dotLabel])
    : isNew ? spokenParts([called, t("new")]) : locked ? spokenParts([called, locked]) : called;
  const [tipProps, tip] = useTip(spokenParts([shortcut ? `${whole} ${keysIn(shortcut)}` : whole, failed && failedWords()]));
  return (
    <>
      <button type="button" className="el-rail__item" aria-current={current ? "page" : undefined} aria-label={name} aria-expanded={expanded}
        data-place={place} aria-keyshortcuts={keys} onClick={onClick} {...tipProps}>
        <span className="el-rail__icon">
          <Icon icon={icon} size="md" />
          {count ? <span className={`el-rail__count el-num${countTone === "danger" ? " el-rail__count--danger" : ""}`} data-count={railBadgeLabel(count) ?? undefined} aria-hidden="true" />
            : dot ? <span className={`el-rail__dot${dotKind ? ` el-rail__dot--${dotKind}` : ""}`} aria-hidden="true" />
              : isNew ? <span className="el-rail__dot el-rail__dot--new" data-testid="rail-new" aria-hidden="true" /> : null}
          {locked && <span className="el-rail__lock" aria-hidden="true"><Icon icon={Icons.LockIcon} size="sm" /></span>}
        </span>
        <span className="el-rail__label" aria-hidden="true">{label}</span>
      </button>
      {tip}
    </>
  );
}

export function railItemProps(place: Place) {
  return { label: railName(place), whole: placeName(place), name: placeSpokenName(place), shortcut: placeKey(place), keys: placeShortcut(place) };
}

/**
 * How the rail shows `total` places in `room` px of `each` px items (a high zoom, UX-07): all of them when they fit;
 * else one fewer than fit, the last slot being "⋯ More" (`more`); and when not even More fits whole (200% in the least
 * window, sooner under Windows' own title row), none, the places then going into the avatar's menu as Help and Setup do.
 * Nothing measured yet (or no layout): all.
 */
export function railFit(total: number, room: number, each: number): { keep: number; more: boolean } {
  if (!(room > 0) || !(each > 0)) return { keep: total, more: false };
  const fit = Math.floor((room + 0.5) / each);
  if (fit >= total) return { keep: total, more: false };
  return fit < 1 ? { keep: 0, more: false } : { keep: fit - 1, more: true };
}

/** The places' names as one phrase ("Library, Projects and Activity"), in the window's language. */
export function placeList(places: readonly RailEntry[]): string {
  const names = places.map(entryName);
  return names.length < 2 ? names.join("") : t(":list and :last", { list: names.slice(0, -1).join(t("shell_context.separator")), last: names[names.length - 1] });
}

/** The avatar's tooltip: the account, and the places it holds when not even More fits (UX-07). */
export function accountTip(held: readonly RailEntry[], failed = false): string {
  const tip = held.length ? t(":places; account, theme and settings", { places: placeList(held) }) : t("Account, theme and settings");
  return failed ? spokenParts([tip, failedWords()]) : tip;
}

/** The places as menu items (More's, or the avatar's when not even More fits), each with its icon, ⌘ key and Activity's
 * count; the page among them is ticked (no tick column otherwise). From `hiddenFrom` on they are the items the person
 * hid (2.0.0-cg), set apart by a hairline. */
export function placeMenuItems<E extends RailEntry>(places: readonly E[], current: Place | null, icons: Record<E, IconType>, activityCount: number | undefined,
  onPick: (place: E) => void, hiddenFrom = -1): MenuItem[] {
  const here = !!current && (places as readonly RailEntry[]).includes(current);
  return places.map((p, i) => ({
    label: entryName(p), icon: icons[p], shortcut: p === "help" ? undefined : placeKey(p), count: p === "activity" ? activityCount || undefined : undefined,
    ...(here ? { checked: current === p, radio: true } : {}), ...(i === hiddenFrom && i > 0 ? { separator: true } : {}), onPick: () => onPick(p),
  }));
}

/**
 * "⋯ More" (UX-07): the places that don't fit whole in the rail (a high zoom), as a menu of them, each with its icon,
 * shortcut and Activity's count. It carries Activity's badge and Live's dot when they are in it, and is the selected
 * item (its menu ticking the page) while the page is one of its places.
 */
export function RailMore<E extends RailEntry>({ places, current, icons, activityCount, activityTone, liveDot, liveDotWords, onPick, hiddenFrom = -1 }: {
  places: readonly E[]; current: Place | null; icons: Record<E, IconType>; activityCount?: number;
  /** Activity's badge colour (UX-08): red, with "something failed" in its words, when something failed. */
  activityTone?: "accent" | "danger";
  liveDot?: boolean; liveDotWords?: string; onPick: (place: E) => void;
  /** Where the items the person hid start (2.0.0-cg; after the ones that don't fit), set apart by a hairline. */
  hiddenFrom?: number;
}) {
  const has = (p: RailEntry) => (places as readonly RailEntry[]).includes(p);
  const count = has("activity") && activityCount ? activityCount : undefined;
  const failed = !!count && activityTone === "danger";
  const dot = !count && has("live") && !!liveDot;
  const here = !!current && has(current);
  const [tipProps, tip] = useTip(failed ? spokenParts([t("More"), failedWords()]) : t("More"));
  const spoken = spokenParts([t("More"), count ? `${placeName("activity")} ${count}` : null, failed ? failedWords() : null,
    has("live") && liveDot && liveDotWords ? `${placeName("live")} ${liveDotWords}` : null]);
  const items = placeMenuItems(places, current, icons, activityCount, onPick, hiddenFrom);
  return (
    <div className="el-rail__more" data-testid="rail-more">
      <Menu label={t("More places")} items={items} align="start" beside
        button={{ variant: "quiet", className: "el-rail__item", "aria-label": spoken, "aria-current": here ? "page" : undefined, ...tipProps,
          text: <><span className="el-rail__icon"><Icon icon={Icons.MoreIcon} size="md" />
            {count ? <span className={`el-rail__count el-num${failed ? " el-rail__count--danger" : ""}`} data-count={railBadgeLabel(count) ?? undefined} aria-hidden="true" />
              : dot ? <span className="el-rail__dot el-rail__dot--live" aria-hidden="true" /> : null}</span>
            <span className="el-rail__label" aria-hidden="true">{t("More")}</span></> }} />
      {tip}
    </div>
  );
}

/**
 * A place's panel: its name, its ⋯ menu and ⊟ (hide; ⌘\ too), what it lists, and its foot. As a flyout (a narrow
 * window) it floats over the page and closes once something in it is chosen, on Esc, or on a press outside.
 */
/** Why a flyout closed: something chosen in it (focus goes to the page), else Esc, a press outside or ⊟ (back to its opener). */
export type FlyoutClose = "chose" | "esc" | "outside" | "hide";

/**
 * Whether the place's panel stands beside the page now: what asks for it (Settings' groups on its own page) isn't offered then.
 * "over": it lies over the page for a moment. The page stays as it looks, but does not offer the same things a second time.
 */
export const PanelShownContext = createContext<boolean | "over">(false);
/**
 * The page header's panel toggle (UX-02): while the place has a panel that is not on the screen, its button at the start
 * of the page header ([PanelToggle]); none otherwise. `onToggle` gets the button, the flyout's opener.
 */
export const PanelToggleContext = createContext<{ label: string; expanded?: boolean; onToggle: (opener: HTMLElement) => void } | null>(null);

/** The panel's toggle at the start of a page header ([▯]): nothing while the panel is shown or the page has none. */
/**
 * A page's own steps back and forward, for the title row's ← → (UX-20), ⌘[ ⌘] (Alt+← → on Windows) and the mouse's
 * side buttons. The shell takes a page's step first, then walks the places visited.
 *
 *   const inShell = usePageHistory({ back: canGoBack ? goBack : null, forward: canGoForward ? goForward : null });
 *
 * - Give a step only while it can be taken: null (or left out) greys that arrow, unless the places have somewhere to go.
 *   Pass null for none at all. Every render publishes what is given now; the newest functions are the ones called.
 * - Several pages at once (a page inside a page): the one mounted last is asked first, then the next.
 * - It returns true inside the shell (the three levels): the page then leaves ⌘[ ⌘] and the side buttons to it. False
 *   anywhere else (classic, a test without the shell): the page answers them itself, as before.
 */
export type PageHistory = { back?: (() => void) | null; forward?: (() => void) | null };
export const PageHistoryContext = createContext<{ set: (id: string, steps: PageHistory | null) => void; withdraw: (id: string) => void } | null>(null);
export function usePageHistory(steps: PageHistory | null): boolean {
  const slot = useContext(PageHistoryContext);
  const id = useId();
  useEffect(() => {
    slot?.set(id, steps);
  });
  useEffect(() => () => slot?.withdraw(id), [slot, id]);
  return !!slot;
}

export function PanelToggle() {
  const toggle = useContext(PanelToggleContext);
  if (!toggle) return null;
  return (
    <span className="el-page__toggle">
      <Button size="sm" variant="quiet" icon={Icons.SidebarIcon} aria-label={toggle.label} aria-expanded={toggle.expanded} title={`${toggle.label} (${keysIn(MAC ? "⌃⌘S" : "Ctrl+\\")})`}
        aria-keyshortcuts={MAC ? "Control+Meta+S Meta+\\" : "Control+\\"} onClick={(e) => toggle.onToggle(e.currentTarget)} />
    </span>
  );
}

export function PlacePanel({ place, menu, actions, onHide, flyout, onClose, children, foot, pin, width = null, resize }: {
  place: Place; menu?: MenuItem[]; onHide: () => void; flyout: boolean; onClose: (why: FlyoutClose) => void; children: ReactNode; foot?: ReactNode;
  /** Buttons of the place's own in the head, after its name (the redesigned Projects' search and New project). */
  actions?: ReactNode;
  /** A small window (UX-02): the pin that docks the panel there, or takes it back to a flyout. */
  pin?: { pinned: boolean; onPin: () => void };
  /** UX-03: the width kept for this place (the CSS's usual width when null). */
  width?: number | null;
  /** UX-03: its edge, which sets the width; let go below 160 px the panel closes. */
  resize?: { width: number; onWidth: (w: number) => void; onReset: () => void; onClose: () => void };
}) {
  const box = useRef<HTMLElement>(null);
  useEffect(() => {
    if (!flyout) return;
    // A press in a menu (the rail's own: More, the avatar's, Customize sidebar…) is not outside: closing here first
    // would take focus back to the rail and the menu with it, before its item is chosen.
    const away = (e: PointerEvent) => {
      if (!box.current?.contains(e.target as Node) && !(e.target as HTMLElement).closest?.('.el-rail, [role="menu"]')) onClose("outside");
    };
    // Esc closes the flyout and nothing else: the page's own Esc (an open recording, filters, a selection) listens on
    // the document and must not hear it. From inside the flyout the panel takes it (onKeyDown below, after its own
    // menus); from outside it (the rail, or nothing focused), this listener does, before anyone else, unless a menu or
    // a dialog there has it.
    const esc = (e: KeyboardEvent) => {
      // A window or a menu open over the flyout, or drawn in it (New label), has the key, wherever the keyboard stands.
      if (e.key !== "Escape" || e.defaultPrevented || overPage()) return;
      const target = e.target instanceof Element ? e.target : null;
      if (target && (box.current?.contains(target) || target.closest('[role="menu"], [role="listbox"], [role="dialog"], [role="alertdialog"]'))) return;
      e.preventDefault();
      e.stopPropagation();
      onClose("esc");
    };
    document.addEventListener("pointerdown", away);
    document.addEventListener("keydown", esc, true);
    box.current?.querySelector<HTMLElement>("button, input")?.focus();
    return () => {
      document.removeEventListener("pointerdown", away);
      document.removeEventListener("keydown", esc, true);
    };
  }, [flyout, onClose]);
  // A flyout closes once something is chosen: a press on a button that isn't a fold, a menu or a field. The menus and
  // windows of its own rows (New label) are drawn in it and would go with it: the button that opens one keeps the panel,
  // and so does a press in the window. The head's buttons keep it too, unless what they open is a window of the page
  // (New project, `data-chooses`): that would lie under the panel.
  const chose = (e: React.MouseEvent) => {
    if (!flyout) return;
    const button = (e.target as HTMLElement).closest("button");
    if (!button || button.hasAttribute("aria-expanded") || button.hasAttribute("aria-haspopup") || button.closest('[role="dialog"], [role="alertdialog"]')) return;
    if (button.closest(".el-panel__head") && !button.hasAttribute("data-chooses")) return;
    window.setTimeout(() => onClose("chose"), 0);
  };
  useEffect(() => {
    if (!flyout) return;
    const done = () => onClose("chose");
    window.addEventListener(PANEL_CHOSEN_EVENT, done);
    return () => window.removeEventListener(PANEL_CHOSEN_EVENT, done);
  }, [flyout, onClose]);
  return (
    <aside ref={box} className={`el-panel${flyout ? " el-panel--flyout" : ""}`} aria-label={t(":place panel", { place: placeName(place) })} onClickCapture={chose}
      style={width ? { ["--el-panel-width" as string]: `${width}px` } : undefined}
      onKeyDown={(e) => {
        if (!flyout || e.key !== "Escape" || e.defaultPrevented) return;
        e.preventDefault();
        e.stopPropagation();
        onClose("esc");
      }}
      data-testid="nav-panel">
      {/* The panel's top cell of the title row: its empty part and its name move the window (UX-20). */}
      <div className="el-panel__head" data-tauri-drag-region="deep">
        <h2 className={`el-panel__title${place === "projects" && peopleNames() ? " el-panel__title--long" : ""}`}>{placeName(place)}</h2>
        {actions}
        {menu && menu.length > 0 && <Menu label={t("More for :name", { name: placeName(place) })} items={menu} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }} />}
        {pin && <Button size="sm" variant="quiet" icon={pin.pinned ? Icons.PinOffIcon : Icons.PinIcon} aria-label={pin.pinned ? t("Unpin the panel") : t("Pin the panel")}
          title={pin.pinned ? t("Unpin: the panel opens over the page in a small window") : t("Pin: keep the panel beside the page in a small window")} onClick={pin.onPin} />}
        <Button size="sm" variant="quiet" icon={Icons.SidebarIcon} aria-label={flyout ? t("Close panel") : t("Hide panel")}
          title={flyout ? t("Close panel (:keys)", { keys: PANEL_KEYS }) : t("Hide panel (:keys)", { keys: PANEL_KEYS })}
          aria-keyshortcuts="Meta+\ Control+\" onClick={flyout ? () => onClose("hide") : onHide} />
      </div>
      <div className="el-panel__body">{children}</div>
      {foot && <div className="el-panel__foot">{foot}</div>}
      {resize && (
        <ResizeEdge label={t("Resize the :place panel", { place: placeName(place) })} side="end" cssVar="--el-panel-width" width={resize.width}
          min={PANEL_MIN} max={PANEL_MAX} closeBelow={PANEL_CLOSE_BELOW} onWidth={resize.onWidth} onReset={resize.onReset} onClose={resize.onClose} />
      )}
    </aside>
  );
}

/**
 * A project in the Projects panel: its folder (`parent_id`, null at the top), whether it is pinned, and whether it is
 * archived (listed last; no server says so yet, PLAN_V2_1_POLISH UX-09 asks for the place).
 */
export type PanelProject = { id: string; name: string; parent_id?: string | null; pinned?: boolean; archived?: boolean };
/** From this many projects (more than 10) the Projects panel has a search box. */
export const PROJECT_SEARCH_FROM = 11;

/** How a panel's list of projects is drawn: its name, and the order of its top level (folders keep theirs). */
export type ProjectList = { label: string; order: (a: PanelProject, b: PanelProject) => number };

/** `roots` at the top of their list (as if in no folder), each with its folders under it (their links kept). */
export function withFolders(roots: readonly PanelProject[], all: readonly PanelProject[]): PanelProject[] {
  const out: PanelProject[] = roots.map((p) => ({ ...p, parent_id: null }));
  const seen = new Set(out.map((p) => p.id));
  for (let i = 0; i < out.length; i++) {
    for (const child of all) {
      if (child.parent_id === out[i].id && !seen.has(child.id)) {
        seen.add(child.id);
        out.push(child);
      }
    }
  }
  return out;
}

/**
 * The keys in the Projects panel's lists: ↑ ↓ (Home, End) go from project to project across Pinned, Projects and
 * Archived; → shows a project's folders, ← folds them (mirrored right to left).
 */
function treeKeys(e: React.KeyboardEvent<HTMLElement>) {
  const target = e.target as HTMLElement;
  if (!target.classList?.contains("el-nav-tree__name")) return;
  const rows = [...e.currentTarget.querySelectorAll<HTMLButtonElement>(".el-nav-tree__name")];
  const at = rows.indexOf(target as HTMLButtonElement);
  const go = (i: number) => {
    e.preventDefault();
    rows[Math.max(0, Math.min(rows.length - 1, i))]?.focus();
  };
  if (e.key === "ArrowDown") return go(at + 1);
  if (e.key === "ArrowUp") return go(at - 1);
  if (e.key === "Home") return go(0);
  if (e.key === "End") return go(rows.length - 1);
  if (e.key !== "ArrowRight" && e.key !== "ArrowLeft") return;
  const rtl = getComputedStyle(target).direction === "rtl";
  const open = (e.key === "ArrowRight") !== rtl;
  const fold = target.closest(".el-nav-tree__row")?.querySelector<HTMLButtonElement>(".el-nav-tree__fold[aria-expanded]");
  if (!fold || (fold.getAttribute("aria-expanded") === "true") === open) return;
  e.preventDefault();
  fold.click();
}

/**
 * The Projects panel (UX-09): the project list, as a chat app's channels. Pinned first, then the rest under Projects
 * (its title opens All projects, the page; its ends sort the list, Name or Recent, and make a New project), then
 * Archived, folded, at the bottom; a search box from 11 projects (Enter opens the first match, ↓ goes into them). A
 * project is in one list only. No rows of views: All projects is the page's title. While the projects are read, shapes
 * of rows; with no project at all the shell shows no panel (the page says how to start).
 */
export function ProjectsPanel({ projects, current, onAll, allCurrent, onOpen, onNew, tree, loading = false, error = null }: {
  projects: readonly PanelProject[]; current: string | null; onAll: () => void; allCurrent: boolean; onOpen: (id: string) => void; onNew?: () => void;
  /** The tree as the sidebar draws it (folds kept), the current project marked. */
  tree: (projects: readonly PanelProject[], current: string | null, onOpen: (id: string) => void, list: ProjectList) => ReactNode;
  /** The projects are being read. */
  loading?: boolean;
  /** They couldn't be read (offline). */
  error?: string | null;
}) {
  const [find, setFind] = useState("");
  const [archivedOpen, setArchivedOpen] = useState(false);
  const [sort, setSort] = useProjectSort();
  // Built once a render that changes it: the sort, or the project opened (Recent moves).
  const order = useMemo(() => projectOrder(sort), [sort, current]);
  const box = useRef<HTMLDivElement>(null);
  const q = find.trim().toLowerCase();
  const live = projects.filter((p) => !p.archived);
  const ids = new Set(live.map((p) => p.id));
  const top = live.filter((p) => !p.parent_id || !ids.has(p.parent_id));
  const pinned = live.filter((p) => p.pinned);
  // A pinned project (a folder too) is under Pinned only, never in the Projects list as well.
  const rest = top.filter((p) => !p.pinned);
  const unpinned = live.filter((p) => !p.pinned);
  const archived = projects.filter((p) => p.archived);
  const matches = q ? projects.filter((p) => p.name.toLowerCase().includes(q)).map((p) => ({ ...p, parent_id: null })).sort(order) : [];
  const sortLabel = t(PROJECT_SORTS.find((s) => s.value === sort)!.label);
  const head = useId();
  const searchKeys = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === "Enter" && matches.length) {
      e.preventDefault();
      onOpen(matches[0].id);
    } else if (e.key === "ArrowDown" && matches.length) {
      e.preventDefault();
      box.current?.querySelector<HTMLButtonElement>(".el-nav-tree__name")?.focus();
    }
  };
  return (
    <div className="el-panel__group el-projects-panel" ref={box} onKeyDown={treeKeys}>
      {projects.length >= PROJECT_SEARCH_FROM && <SearchField label={t("Search projects")} value={find} onChange={setFind} onKeyDown={searchKeys} className="el-panel__search" />}
      {q ? (
        matches.length ? tree(matches, current, onOpen, { label: t("Matches"), order })
          : <p className="el-caption el-secondary el-panel__none">{t("No project matches")}</p>
      ) : (
        <>
          {pinned.length > 0 && (
            <section className="el-nav-section" aria-labelledby={`${head}-pinned`}>
              <div className="el-nav-section__head"><h3 className="el-nav-section__title el-caption" id={`${head}-pinned`}>{t("Pinned")}</h3></div>
              {tree(withFolders(pinned, live), current, onOpen, { label: t("Pinned"), order })}
            </section>
          )}
          <section className="el-nav-section" aria-labelledby={`${head}-all`}>
            <div className="el-nav-section__head">
              <h3 className="el-nav-section__heading" id={`${head}-all`}>
                <button type="button" className="el-nav-section__link el-caption" aria-current={allCurrent ? "page" : undefined} aria-label={t("All projects")} title={t("All projects")}
                  onClick={onAll}>{placeText("name")}</button>
              </h3>
              <Menu label={t("Sort projects")} align="start"
                items={PROJECT_SORTS.map((s) => ({ label: t(s.label), radio: true, checked: s.value === sort, onPick: () => setSort(s.value) }))}
                button={{ variant: "quiet", size: "sm", icon: Icons.SortIcon, "aria-label": t("Sort projects: :sort", { sort: sortLabel }), title: t("Sort projects: :sort", { sort: sortLabel }) }} />
              {onNew && <Button size="sm" variant="quiet" icon={Icons.PlusIcon} aria-label={t("New project")} title={t("New project")} onClick={onNew} />}
            </div>
            {loading ? (
              <Loading label={t("Loading projects")} className="el-panel__loading">
                {[0, 1, 2].map((n) => <span key={n} className="el-panel__skeleton"><Skeleton width={n === 1 ? "medium" : "long"} /></span>)}
              </Loading>
            ) : error && projects.length === 0 ? (
              <p className="el-caption el-secondary el-panel__none" role="status">{t("Couldn't load the projects.")}</p>
            ) : rest.length > 0 && tree(withFolders(rest, unpinned), current, onOpen, { label: placeText("name"), order })}
          </section>
          {archived.length > 0 && (
            <section className="el-nav-section" aria-labelledby={`${head}-archived`}>
              <div className="el-nav-section__head">
                <h3 className="el-nav-section__heading" id={`${head}-archived`}>
                  <button type="button" className="el-nav-section__title el-caption" aria-expanded={archivedOpen} onClick={() => setArchivedOpen((o) => !o)}>
                    <Icon icon={archivedOpen ? Icons.ChevronDownIcon : Icons.ChevronEndIcon} directional />{t("Archived")}{" "}
                    <span className="el-nav-item__count el-caption el-num el-nav-item__count--quiet">{archived.length}</span>
                  </button>
                </h3>
              </div>
              {archivedOpen && tree(withFolders(archived.filter((p) => !p.parent_id || !archived.some((a) => a.id === p.parent_id)), archived), current, onOpen,
                { label: t("Archived"), order })}
            </section>
          )}
        </>
      )}
    </div>
  );
}

/** While recordings are dragged: No project takes them out of their project (shown only then). */
export function NoProjectDrop() {
  return (
    <div className="el-nav-drop" aria-hidden="true" {...{ [DROP_ATTRIBUTE]: "" }}>
      <Icon icon={Icons.InboxIcon} /><span>{t("No project")}</span>
    </div>
  );
}
