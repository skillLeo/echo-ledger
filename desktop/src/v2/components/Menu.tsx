import { Fragment, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type KeyboardEvent, type MutableRefObject, type ReactNode, type Ref, type RefObject } from "react";
import { createPortal } from "react-dom";
import { Button, Icon, type ButtonProps, type IconType } from "./Button";
import { CheckIcon, ChevronDownIcon, ChevronEndIcon, MinusIcon, PlusIcon } from "./icons";
import { fieldDir, t } from "../../i18n";
import { useEscFromNothing } from "../../lib/overPage";
import { placeRowMenu, placeSubMenu, type RowMenuFrom } from "./rowMenuPlace";
import { edgeAttributes, useScrollEdges } from "./scrollEdges";

/**
 * One action in a menu. `group` puts a small header above the first item of each group (Organise, Export, Danger);
 * `items` makes it a sub-menu (Export ▸); `shortcut` shows the key on the end side ("⌘A", "Del").
 */
export type MenuItem = {
  label: string;
  onPick?: () => void;
  danger?: boolean;
  icon?: IconType;
  shortcut?: string;
  group?: string;
  items?: readonly MenuItem[];
  disabled?: boolean;
  /** A filter's tick (menuitemcheckbox) or one choice of several (menuitemradio, with `radio`). */
  checked?: boolean;
  radio?: boolean;
  /** Picking it leaves the menu open (ticking several filters in a row). */
  keepOpen?: boolean;
  /** A number on the end side (how many recordings a filter value has). */
  count?: number;
  /** A hairline above this item, setting it and those after it apart without a header (Delete list…, New list…). */
  separator?: boolean;
  /** The command it sends (v2/actions/actions.json, UX-21): its words, keys and what it does come from there. */
  action?: string;
  /** One of its sub-menu's choices (a label, a project, a format, a sort order): its words are the choice's own, and its
   * `action` is the sub-menu's (UX-22). */
  choice?: string;
  /**
   * A row that steps a value (UX-07: "Zoom  [−] 100% [+]", as in Chrome's menu): its two buttons and the value between
   * them. The menu stays open. From the keyboard, on the row: − and + (or ← and →, mirrored right to left) step it.
   */
  stepper?: { value: string; down: { label: string; onPick: () => void; disabled?: boolean }; up: { label: string; onPick: () => void; disabled?: boolean } };
  /** Drawn where its icon goes, in place of one: a label's icon or dot in its colour (labels_v2). */
  mark?: ReactNode;
  /** A sub-menu's search field on top (labels_v2's Labels ▸): see MenuSearch. */
  search?: MenuSearch;
};

/**
 * A search field on top of a list (labels_v2: the Labels list, LABELS.md 5). Typing keeps the choices whose words hold
 * what was typed (capitals and accents ignored) and hides the rest (New label… too); when none is left, `create` makes
 * the one item shown ("Create label “xyz”"). ↓ goes from the field to the first item, ↑ on the first item back to the
 * field; Enter picks the first one left; Esc empties the field, then closes the list.
 */
export type MenuSearch = { label: string; create?: (query: string) => MenuItem | null };

/** Words compared as a search compares them: capitals and accents (and Urdu's marks) ignored. */
const fold = (words: string) => words.normalize("NFKD").replace(/\p{M}/gu, "").toLocaleLowerCase();

/** The items a search shows: the choices that match, or the one `create` makes when none does. */
export function searched(items: readonly MenuItem[], search: MenuSearch | undefined, query: string): readonly MenuItem[] {
  const q = fold(query.trim());
  if (!search || !q) return items;
  const found = items.filter((item) => item.choice !== undefined && fold(item.label).includes(q)).map((item) => (item.separator ? { ...item, separator: false } : item));
  if (found.length) return found;
  const made = search.create?.(query.trim());
  return made ? [made] : [];
}

const ITEM_ROLES = '[role="menuitem"], [role="menuitemcheckbox"], [role="menuitemradio"]';

type ListProps = {
  label: string;
  items: readonly MenuItem[];
  id?: string;
  className: string;
  /** The item to focus first. */
  initial: number;
  /** Closes this level only: Esc, or ArrowLeft in a sub-menu (focus goes back to what opened it). */
  onBack: () => void;
  /** Closes the whole menu without giving focus back (Tab moves on). */
  onLeave: () => void;
  /** An item was picked: the whole menu closes, focus goes back to its opener, then the action runs. */
  onPick: (item: MenuItem) => void;
  /**
   * Focus went to something outside the menu and what opened it (a click on a field, a screen reader's move): the whole
   * menu closes where it is, focus left where it went. `to` is where it went.
   */
  onAway?: (to: Element) => void;
  style?: CSSProperties;
  listRef?: Ref<HTMLUListElement>;
  /** A sub-menu shown in place under its item (its parent scrolls, so a flyout would be cut off). */
  inline?: boolean;
  /**
   * What opened it (a button's menu): the list then floats in its own layer above the app (the sidebar, a panel that
   * clips, a dialog), under or over this element, aligned to its `align` edge (placeMenu).
   */
  anchor?: HTMLElement | null;
  align?: "start" | "end";
  /** A title line on top, not an item ("3 recordings", UX-22). */
  title?: string;
  /** Shown above the items, not one of them (the account menu's avatar, name, email and plan). */
  header?: ReactNode;
  /** A button's menu that opens over its button when it fits there (placeMenu's `up`). */
  up?: boolean;
  /** A rail's menu, an open recording's: beside its button when it fits whole neither under nor over it (placeMenu's `beside`). */
  beside?: boolean;
  /**
   * In a row's menu (ROW_MENU.md, RowMenu): whether the menu around it opened towards the start. Its sub-menus are then
   * placed by placeSubMenu (8 px from every edge, the same way as their menu).
   */
  rowFlip?: boolean;
  /** The height its opener gave it (a row's menu taller than the window): it scrolls, its sub-menus open in place. */
  room?: number;
  /** A search field on top (MenuSearch). */
  search?: MenuSearch;
};

/** The gap a menu keeps from the window's edges. */
const EDGE = 8;
/** The gap between a button and its menu. */
const GAP = 4;
export const rtl = (el: Element | null) => !!el && getComputedStyle(el).direction === "rtl";

type Box = { left: number; top: number; right: number; bottom: number };
export type MenuPlace = { left: number; top: number; up: boolean; room?: number; beside?: boolean };

/** Spots a floating list never covers, as drawn now: the Mac window buttons' (their spot is marked data-keep-clear). */
const keepClearSpots = (): Box[] => [...document.querySelectorAll<HTMLElement>("[data-keep-clear]")]
  .map((spot) => spot.getBoundingClientRect()).filter((box) => box.width > 0 && box.height > 0);

/**
 * Where a button's menu goes (pure; viewport coordinates). Under its button, or over it when it doesn't fit below and
 * there is more room above (taller than its room, it scrolls). Aligned to the button's `align` edge (end: the menu's
 * end under the button's end; in right to left the ends are on the left); when that would run out of `region` (the
 * part of the window the button is in: the page beside the sidebar), the other edge; when neither fits, moved just far
 * enough to stay inside. A menu wider than the region stays inside the window instead (it floats above the rest).
 * Always EDGE from the window's edges, and from the Mac window buttons (`keepClear`): drawn by the system over the page,
 * they would cover a menu's corner.
 */
export function placeMenu({ anchor, size, region, view, align, rtl: rightToLeft, up: upward = false, beside = false, keepClear = [] }: {
  anchor: Box; size: { width: number; height: number }; region: Box; view: { width: number; height: number }; align: "start" | "end"; rtl: boolean;
  /** Over its button whenever it fits there, or there is more room there than below (the rail's avatar, UX-18). */
  up?: boolean;
  /**
   * A rail's menu (More, the avatar's), its button as wide as the rail: when it fits whole neither under nor over its
   * button, it opens beside it on its end side instead, level with it (its foot with the button's foot with `up`), moved
   * just enough to stay inside the window; so it shows whole wherever the window is tall enough (a high zoom). A button
   * at the window's other edge (an open recording's ⋯) has that room on its start side.
   */
  beside?: boolean;
  /** Spots at the window's top it never covers (the Mac window buttons'): across one's columns, it starts EDGE under it. */
  keepClear?: readonly Box[];
}): MenuPlace {
  const win = { left: EDGE, right: view.width - EDGE };
  const inside = { left: Math.max(region.left, win.left), right: Math.min(region.right, win.right) };
  const room = size.width <= inside.right - inside.left ? inside : win;
  const startLeft = rightToLeft ? anchor.right - size.width : anchor.left;
  const endLeft = rightToLeft ? anchor.left : anchor.right - size.width;
  const fits = (left: number) => left >= room.left && left + size.width <= room.right;
  const [first, second] = align === "end" ? [endLeft, startLeft] : [startLeft, endLeft];
  const left = Math.max(win.left, fits(first) ? first : fits(second) ? second : Math.max(room.left, Math.min(first, room.right - size.width)));
  // The highest it may start at a left: EDGE under the window's top, or under a spot whose columns it crosses.
  const topAt = (at: number) => keepClear.reduce((top, spot) => (at < spot.right && at + size.width > spot.left ? Math.max(top, spot.bottom + EDGE) : top), EDGE);
  const below = view.height - EDGE - (anchor.bottom + GAP);
  const above = anchor.top - GAP - topAt(left);
  if (beside && size.height > below && size.height > above) {
    const before = anchor.left - GAP - size.width;
    const after = anchor.right + GAP;
    const [endSide, startSide] = rightToLeft ? [before, after] : [after, before];
    const holds = (at: number) => at >= win.left && at + size.width <= win.right;
    const sideLeft = !holds(endSide) && holds(startSide) ? startSide : Math.max(win.left, Math.min(endSide, win.right - size.width));
    const highest = topAt(sideLeft);
    const space = Math.floor(view.height - EDGE - highest);
    const height = Math.min(size.height, space);
    const level = upward ? anchor.bottom - height : anchor.top;
    return {
      left: Math.round(sideLeft),
      top: Math.round(Math.max(highest, Math.min(level, view.height - EDGE - height))),
      up: false,
      beside: true,
      room: size.height > space ? space : undefined,
    };
  }
  const up = upward ? size.height <= above || above > below : size.height > below && above > below;
  const space = Math.floor(up ? above : below);
  const height = Math.min(size.height, space);
  return {
    left: Math.round(left),
    top: Math.round(up ? anchor.top - GAP - height : anchor.bottom + GAP),
    up,
    room: size.height > space ? space : undefined,
  };
}

/** The part of the window `el` is shown in: its nearest ancestor that clips (a scrolling panel, the sidebar). */
export function regionOf(el: HTMLElement): Box {
  for (let at = el.parentElement; at && at !== document.body; at = at.parentElement) {
    const style = getComputedStyle(at);
    if (/auto|scroll|hidden|clip/.test(`${style.overflow} ${style.overflowX} ${style.overflowY}`)) return at.getBoundingClientRect();
  }
  return { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };
}

/**
 * A floating list's own layer, at the end of the page and above everything (the sidebar, a panel that clips, a
 * dialog), in the language and direction of where it opened, with the v2 look.
 */
export function Layer({ from, children }: { from: Element | null; children: ReactNode }) {
  const dir = from ? getComputedStyle(from).direction : undefined;
  const lang = from?.closest("[lang]")?.getAttribute("lang") ?? undefined;
  return createPortal(<div className="el-root el-embedded el-layer" dir={dir === "rtl" ? "rtl" : dir ? "ltr" : undefined} lang={lang}>{children}</div>, document.body);
}

/**
 * The list itself: arrow keys, Home and End move; Enter, Space or ArrowRight opens a sub-menu; Esc closes a level.
 * Exported for openers of their own (SplitButton); a page uses Menu or ContextMenu.
 */
export function MenuList({ label, items: given, id, className, initial, onBack, onLeave, onPick, onAway, style, listRef, inline = false, anchor, align = "end", title, header, up: upward, beside, rowFlip, room: heldTo, search }: ListProps) {
  // With a search field, the list starts on the field (-1) and shows what the search keeps.
  const [query, setQuery] = useState("");
  const items = useMemo(() => searched(given, search, query), [given, search, query]);
  const field = useRef<HTMLInputElement | null>(null);
  const [active, setActive] = useState(search ? -1 : initial);
  const [sub, setSub] = useState<number | null>(null);
  const headerId = useId();
  const titleId = useId();
  // A stepping row's description for assistive tools (its − and + buttons are the pointer's).
  const stepHintId = useId();
  const own = useRef<HTMLUListElement | null>(null);
  const setRef = (el: HTMLUListElement | null) => {
    own.current = el;
    if (typeof listRef === "function") listRef(el);
    else if (listRef) (listRef as MutableRefObject<HTMLUListElement | null>).current = el;
  };
  useEscFromNothing(own, onBack);
  // The list stays inside the window, measured once where it first opens (never again from a moved spot, so it can't
  // flicker). A sub-menu with no room on its end side opens on the start side, and moves up when it would run off the
  // bottom. A button's menu with no room below opens upwards when there is more room above (a ⋮ on the last rows). A
  // list taller than its room scrolls inside it; its sub-menus then open in place under their item.
  const [fit, setFit] = useState<{ flip?: boolean; up?: boolean; shift?: number; room?: number }>({});
  // A button's menu floats: placed from its button (placeMenu), and again when the window or a page under it moves.
  const floating = !!anchor;
  const [place, setPlace] = useState<MenuPlace | null>(null);
  useLayoutEffect(() => {
    const el = own.current;
    if (!el || !anchor) return;
    const put = () => {
      const box = el.getBoundingClientRect();
      const size = { width: box.width, height: Math.max(box.height, el.scrollHeight) };
      const next = placeMenu({ anchor: anchor.getBoundingClientRect(), size, region: regionOf(anchor), view: { width: window.innerWidth, height: window.innerHeight }, align, rtl: rtl(anchor),
        up: upward, beside, keepClear: keepClearSpots() });
      setPlace((now) => (now && now.left === next.left && now.top === next.top && now.up === next.up && now.room === next.room ? now : next));
    };
    put();
    window.addEventListener("resize", put);
    document.addEventListener("scroll", put, true);
    return () => {
      window.removeEventListener("resize", put);
      document.removeEventListener("scroll", put, true);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [anchor]);
  useLayoutEffect(() => {
    const el = own.current;
    if (!el || inline || floating) return;
    const box = el.getBoundingClientRect();
    if (!box.height) return;
    const bottom = window.innerHeight - EDGE;
    if (className.includes("el-menu--sub") && rowFlip !== undefined) {
      // A row menu's sub-menu: beside its item, the way its menu opened, 8 px inside the window (ROW_MENU.md 4).
      const item = el.parentElement?.getBoundingClientRect();
      const placed = placeSubMenu({ item: item && item.height ? item : box, size: box, view: { width: window.innerWidth, height: window.innerHeight }, rtl: rtl(el), flipped: rowFlip });
      setFit({ flip: placed.side === "start", shift: placed.shift || undefined, room: placed.room });
      return;
    }
    if (className.includes("el-menu--sub")) {
      // Moved up as far as the top edge allows; still taller than the window, it scrolls.
      const room = window.innerHeight - 2 * EDGE;
      setFit({
        flip: box.right > window.innerWidth || box.left < 0,
        shift: box.bottom > bottom ? Math.min(box.bottom - bottom, Math.max(0, box.top - EDGE)) : undefined,
        room: box.height > room ? room : undefined,
      });
      return;
    }
    if (className.includes("el-menu--context")) {
      const room = window.innerHeight - 2 * EDGE;
      if (box.height > room) setFit({ room });
      return;
    }
    if (box.bottom <= bottom) return;
    const anchor = el.parentElement?.getBoundingClientRect();
    const above = (anchor?.top ?? box.top) - EDGE;
    const below = bottom - box.top;
    const up = above > below;
    const room = Math.floor(up ? above : below);
    setFit({ up, room: box.height > room ? room : undefined });
    // Measured once, when the list opens.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const room = floating ? place?.room : heldTo ?? fit.room;
  const edges = useScrollEdges(own, !!room);
  const fitted: CSSProperties = {
    ...style,
    ...(floating ? { left: place?.left ?? 0, top: place?.top ?? 0 } : {}),
    ...(fit.shift ? { transform: `translateY(-${fit.shift}px)` } : {}),
    ...(room ? { maxBlockSize: `${room}px`, overflowY: "auto" } : {}),
  };
  // A row's menu is hidden until its place is known, and nothing hidden takes the keyboard: it is asked for after that.
  const waiting = style?.visibility === "hidden";
  useEffect(() => {
    if (sub !== null || waiting) return;
    if (active < 0) {
      field.current?.focus();
      return;
    }
    own.current?.querySelectorAll<HTMLElement>(`:scope > li > :is(${ITEM_ROLES}), :scope > li > [role="group"] > li > :is(${ITEM_ROLES})`)[active]?.focus();
  }, [active, sub, waiting]);
  // The page under an open menu holds still, as under the system's own menus: the wheel scrolls only the menu (a list
  // taller than its room). A button's menu follows its button, so a page scrolled under it took the menu out of the
  // window with keyboard focus on its item. A sub-menu is inside its menu: the menu's own hold is enough.
  const top = !className.includes("el-menu--sub");
  useEffect(() => {
    if (!top) return;
    const hold = (e: WheelEvent) => {
      if (!own.current?.contains(e.target as Node)) e.preventDefault();
    };
    window.addEventListener("wheel", hold, { capture: true, passive: false });
    return () => window.removeEventListener("wheel", hold, { capture: true });
  }, [top]);
  // Focus that lands outside the menu and what opened it closes the menu where it is (onAway).
  const away = useRef(onAway);
  away.current = onAway;
  const closesAway = !!onAway;
  useEffect(() => {
    if (!closesAway) return;
    const moved = (e: FocusEvent) => {
      const to = e.target;
      if (!(to instanceof Element) || own.current?.contains(to) || anchor?.contains(to)) return;
      away.current?.(to);
    };
    document.addEventListener("focusin", moved);
    return () => document.removeEventListener("focusin", moved);
  }, [closesAway, anchor]);

  const openSub = (i: number) => {
    if (items[i]?.items?.length && !items[i].disabled) setSub(i);
  };
  const choose = (i: number) => {
    const item = items[i];
    if (!item || item.disabled || item.stepper) return;
    if (item.items?.length) openSub(i);
    else if (item.keepOpen) item.onPick?.();
    else onPick(item);
  };
  const keyDown = (e: KeyboardEvent<HTMLUListElement>) => {
    // The nearest list handles a key; a sub-menu's keys never reach the menu around it.
    e.stopPropagation();
    // In the search field the keys type, ← and → move in the words; only these leave it or act (MenuSearch).
    if (e.target === field.current) {
      if (e.key === "ArrowDown" || e.key === "ArrowUp") {
        e.preventDefault();
        if (items.length) setActive(e.key === "ArrowDown" ? 0 : items.length - 1);
      } else if (e.key === "Enter") {
        e.preventDefault();
        if (query.trim() && items.length && !e.repeat) choose(0);
      } else if (e.key === "Escape") {
        e.preventDefault();
        if (query) setQuery("");
        else onBack();
      } else if (e.key === "Tab") {
        if (e.shiftKey) e.preventDefault();
        onLeave();
      }
      return;
    }
    // A held Enter or Space that opened the menu repeats into it: only a fresh press picks.
    if (e.repeat && (e.key === "Enter" || e.key === " ")) {
      e.preventDefault();
      return;
    }
    const last = items.length - 1;
    const forward = rtl(own.current) ? "ArrowLeft" : "ArrowRight";
    const backward = rtl(own.current) ? "ArrowRight" : "ArrowLeft";
    // A stepping row: − and + (and ← →) step its value; the menu stays open.
    const stepper = items[active]?.stepper;
    if (stepper && sub === null) {
      const step = e.key === "+" || e.key === "=" || e.key === forward ? stepper.up : e.key === "-" || e.key === "−" || e.key === backward ? stepper.down : null;
      if (step) {
        e.preventDefault();
        if (!step.disabled) step.onPick();
        return;
      }
    }
    if (e.key === "ArrowDown") { e.preventDefault(); setActive((a) => (a >= last ? (search ? -1 : 0) : a + 1)); }
    else if (e.key === "ArrowUp") { e.preventDefault(); setActive((a) => (a <= 0 ? (search ? -1 : last) : a - 1)); }
    else if (e.key === "Home") { e.preventDefault(); setActive(0); }
    else if (e.key === "End") { e.preventDefault(); setActive(last); }
    else if (e.key === "Enter" || e.key === " ") { e.preventDefault(); choose(active); }
    else if (e.key === forward) { e.preventDefault(); openSub(active); }
    else if (e.key === backward && className.includes("el-menu--sub")) { e.preventDefault(); onBack(); }
    else if (e.key === "Escape") { e.preventDefault(); onBack(); }
    // Tab leaves the menu: it closes and focus goes back to what opened it. Tab then moves on from there (the browser's
    // own step); Shift+Tab stays on it, so focus lands on the button, not on whatever is before it.
    else if (e.key === "Tab") {
      if (e.shiftKey) e.preventDefault();
      onLeave();
    }
  };

  // When some items carry a tick, the others keep its column empty so every label starts in the same place.
  const ticks = items.some((it) => it.checked !== undefined);
  const row = (item: MenuItem, i: number) => {
    const subOpen = sub === i;
    return (
      <Fragment key={`${item.group ?? ""}:${item.label}`}>
      {item.separator && i > 0 && <li role="separator" className="el-menu__separator" />}
      <li role="none" className="el-menu__item">
        <div role={item.checked === undefined ? "menuitem" : item.radio ? "menuitemradio" : "menuitemcheckbox"} aria-checked={item.checked} tabIndex={i === active && sub === null ? 0 : -1} aria-disabled={item.disabled || undefined}
          aria-label={item.stepper ? `${item.label}, ${item.stepper.value}` : undefined} aria-describedby={item.stepper ? stepHintId : undefined}
          aria-haspopup={item.items ? "menu" : undefined} aria-expanded={item.items ? subOpen : undefined}
          aria-keyshortcuts={item.shortcut ? keyNames(item.shortcut) : undefined}
          className={`el-menu__option${item.danger ? " el-menu__option--danger" : ""}`}
          data-action={item.action}
          data-active={i === active || undefined}
          onMouseEnter={() => { setActive(i); if (!room) setSub(item.items ? i : null); }}
          // A click on an item with a sub-menu opens it and keeps it open, as the systems' menus do (the pointer's
          // arrival opened it a moment before); only one shown in place, under its item, closes again on a click.
          onClick={() => (item.items ? setSub(room && subOpen ? null : i) : choose(i))}>
          {item.checked !== undefined ? <span className="el-menu__check" aria-hidden="true">{item.checked && <Icon icon={CheckIcon} />}</span>
            : ticks && <span className="el-menu__check" aria-hidden="true" />}
          {item.mark ? <span className="el-menu__mark" aria-hidden="true">{item.mark}</span>
            : item.icon ? <Icon icon={item.icon} /> : item.checked === undefined && <span className="el-menu__icon-space" aria-hidden="true" />}
          {/* An item's words keep their own order in a right-to-left window ("3 recordings…", not "…recordings 3"), set
              apart in a <bdi>; the label itself follows the menu's side, so they sit by their icon. */}
          <span className="el-menu__label"><bdi>{item.label}</bdi></span>
          {item.stepper && (
            <span className="el-menu__stepper">
              {/* The row says its name and value ("Zoom, 110%") and how to change it; these two are for the pointer. */}
              <span className="el-visually-hidden" id={stepHintId}>{t("Press + or − to change")}</span>
              {([["down", MinusIcon], ["up", PlusIcon]] as const).map(([which, glyph], k) => {
                const step = item.stepper![which];
                const button = (
                  <button key={which} type="button" className="el-menu__step" tabIndex={-1} aria-hidden="true" title={step.label} disabled={step.disabled}
                    onClick={(e) => { e.stopPropagation(); step.onPick(); }}><Icon icon={glyph} /></button>
                );
                return k === 0 ? [button, <span key="value" className="el-menu__step-value el-num" aria-hidden="true">{item.stepper!.value}</span>] : button;
              })}
            </span>
          )}
          {item.count !== undefined && <span className="el-menu__shortcut el-caption el-num" aria-hidden="true">{item.count}</span>}
          {/* A chord reads left to right in every language (⇧⌘L, never L⌘⇧ in a right-to-left menu). */}
          {item.shortcut && <kbd className="el-menu__shortcut el-caption" dir="ltr" aria-hidden="true">{item.shortcut}</kbd>}
          {item.items && <Icon icon={ChevronEndIcon} directional />}
        </div>
        {subOpen && item.items && (
          <MenuList label={item.label} items={item.items} className={`el-menu el-menu--sub${room ? " el-menu--inline" : ""}`} initial={0}
            inline={!!room} onBack={() => { setSub(null); }} onLeave={onLeave} onPick={onPick} rowFlip={rowFlip === undefined ? undefined : fit.flip ?? rowFlip} search={item.search} />
        )}
      </li>
      </Fragment>
    );
  };

  const list = (
    <ul className={`${className}${floating ? " el-menu--floating" : ""}${items.some((i) => i.items) ? " el-menu--has-sub" : ""}`} role="menu" id={id} aria-label={label} ref={setRef}
      aria-describedby={header ? headerId : title ? titleId : undefined}
      onKeyDown={keyDown} style={fitted} {...edgeAttributes(edges)} data-flip={fit.flip || undefined} data-up={(floating ? place?.up : fit.up) || undefined}>
      {/* The title is no item: the menu is described by it, so a screen reader hears it on opening. */}
      {title && <li role="presentation" id={titleId} className="el-menu__title el-caption el-body-strong">{title}</li>}
      {header && <li role="none" id={headerId} className="el-menu__header">{header}</li>}
      {search && (
        <li role="none" className="el-menu__search">
          <input ref={field} type="text" className="el-menu__search-field" aria-label={search.label} placeholder={search.label} value={query} dir={fieldDir(query, search.label)}
            autoComplete="off" autoCorrect="off" autoCapitalize="off" spellCheck={false} tabIndex={active < 0 && sub === null ? 0 : -1}
            onChange={(e) => { setQuery(e.target.value); setSub(null); }} onFocus={() => { setActive(-1); setSub(null); }} />
        </li>
      )}
      {search && !items.length && <li role="presentation" className="el-menu__empty el-caption">{t("No matches")}</li>}
      {runs(items).map(({ group, from, to }) => {
        const rows = items.slice(from, to).map((item, k) => row(item, from + k));
        if (!group) return rows;
        // A titled group is announced as one: its own role="group" named by its header, so a screen reader hears
        // "Sort, group" and each section's ticks are a radio set of their own (Sort, Group by, Density).
        return (
          <li key={`g-${group}:${from}`} role="none" className="el-menu__section">
            <ul role="group" aria-label={group}>
              <li role="presentation" aria-hidden="true" className="el-menu__group el-caption">{group}</li>
              {rows}
            </ul>
          </li>
        );
      })}
    </ul>
  );
  return floating ? <Layer from={anchor ?? null}>{list}</Layer> : list;
}

/** Consecutive items with the same `group` (none: ungrouped), as index ranges [from, to). */
function runs(items: readonly MenuItem[]): { group?: string; from: number; to: number }[] {
  const out: { group?: string; from: number; to: number }[] = [];
  items.forEach((item, i) => {
    const last = out[out.length - 1];
    if (last && last.group === item.group) last.to = i + 1;
    else out.push({ group: item.group, from: i, to: i + 1 });
  });
  return out;
}

/** "⌘A" → "Meta+A", "Del" → "Delete", for aria-keyshortcuts. */
function keyNames(shortcut: string): string {
  return shortcut.replace("⌘", "Meta+").replace("Ctrl+", "Control+").replace(/^Del$/, "Delete").replace("⇧", "Shift+");
}

/**
 * A button that opens a list of actions (a project's menu, a recording's ⋮). The list is a menu: arrow keys, Home and
 * End move, Enter picks, Esc closes and gives focus back to the button; a press outside closes it.
 */
export function Menu({ label, items: given, button, chip, header, align, up, beside, openSeq, returnTo }: {
  label: string;
  /** The items, or a function that makes them when the menu opens (a row's ⋮ in a long list). */
  items: readonly MenuItem[] | (() => readonly MenuItem[]);
  /** The button's words: a string, or words in an element of their own (a count and its words as one piece). */
  button?: Omit<ButtonProps, "onClick" | "children"> & { text?: ReactNode };
  /** A filter chip opens it instead of a button: its words, and filled while the filter is on. */
  chip?: { text: string; on: boolean };
  /** Above the items (see MenuList). */
  header?: ReactNode;
  /** Which edge of the button the list lines up with (default: a chip's start, a button's end). */
  align?: "start" | "end";
  /** Opens over the button whenever it fits there (the rail's avatar at the window's foot, UX-18). */
  up?: boolean;
  /** A rail's menu, an open recording's: beside its button when it fits whole neither under nor over it (placeMenu). */
  beside?: boolean;
  /** Opens the menu on its first item each time it changes (Windows' menu on Alt or F10: shell/AppMenu.tsx). */
  openSeq?: number;
  /** Where focus goes back when the menu closes without a pick (the field it was opened from), else its button. */
  returnTo?: () => HTMLElement | null | undefined;
}) {
  const id = useId();
  // The items are made when the menu opens and kept while it is open.
  const [open, setOpen] = useState<false | { at: number; items: readonly MenuItem[] }>(false);
  const make = () => (typeof given === "function" ? given() : given);
  const root = useRef<HTMLDivElement>(null);
  const opener = useRef<HTMLButtonElement>(null);
  // The list floats in a layer of its own (MenuList's anchor), outside the button's element.
  const list = useRef<HTMLUListElement | null>(null);

  useEffect(() => {
    if (!open) return;
    const away = (e: PointerEvent) => {
      if (!root.current?.contains(e.target as Node) && !list.current?.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener("pointerdown", away);
    return () => document.removeEventListener("pointerdown", away);
  }, [open]);

  // Esc, and Tab too: the list floats elsewhere in the page, so focus goes back to the button (Tab then moves on from it).
  const close = () => {
    setOpen(false);
    (returnTo?.() ?? opener.current)?.focus();
  };
  const seen = useRef(openSeq);
  useEffect(() => {
    if (openSeq === seen.current) return;
    seen.current = openSeq;
    setOpen({ at: 0, items: make() });
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only a new number opens it
  }, [openSeq]);
  // A pick closes the menu and gives focus back to its button before the action (a dialog then returns it there).
  const pick = (item: MenuItem) => {
    close();
    item.onPick?.();
  };
  // ArrowDown or ArrowUp on the button opens the menu on its first or last item.
  const openerKey = (e: KeyboardEvent<HTMLButtonElement>) => {
    if (e.key !== "ArrowDown" && e.key !== "ArrowUp") return;
    e.preventDefault();
    const items = make();
    setOpen({ at: e.key === "ArrowDown" ? 0 : items.length - 1, items });
  };
  const { text, ...buttonProps } = button ?? {};
  const press = () => setOpen(open ? false : { at: 0, items: make() });

  return (
    <div className="el-menu-anchor" ref={root}>
      {chip ? (
        <button type="button" ref={opener} className={`el-chip el-chip--menu${chip.on ? " el-chip--on" : ""}`} dir="auto" aria-haspopup="menu"
          aria-expanded={!!open} aria-controls={open ? `${id}-menu` : undefined} onClick={press} onKeyDown={openerKey}>
          {chip.text}<Icon icon={ChevronDownIcon} />
        </button>
      ) : (
        <Button {...buttonProps} ref={opener} aria-label={text ? buttonProps["aria-label"] : label} aria-haspopup="menu" aria-expanded={!!open} aria-controls={open ? `${id}-menu` : undefined}
          onClick={press} onKeyDown={openerKey}>{text}</Button>
      )}
      {open && (
        <MenuList label={label} items={typeof given === "function" ? open.items : given} id={`${id}-menu`} className={chip ? "el-menu el-menu--start" : "el-menu el-menu--end"} initial={open.at}
          anchor={root.current} align={align ?? (chip ? "start" : "end")} listRef={list} header={header} up={up} beside={beside}
          onBack={close} onLeave={close} onPick={pick} onAway={() => setOpen(false)} />
      )}
    </div>
  );
}

/**
 * Where a right-click menu goes (pure; viewport coordinates): its start corner at the pointer, so it opens to the
 * pointer's end side (right in English, left in right to left, D-256), and its sub-menus keep opening on that same side.
 * Moved just far enough to stay inside the window; the left is returned either way, since the list is placed by it.
 */
export function placeContextMenu({ at, size, view, rtl: rightToLeft, above = false }: {
  at: { x: number; y: number }; size: { width: number; height: number }; view: { width: number; height: number }; rtl: boolean;
  /** Its bottom at the point, so it opens upwards (the panel's status line at the window's foot, UX-05). */
  above?: boolean;
}): { x: number; y: number } {
  const left = rightToLeft ? at.x - size.width : at.x;
  return {
    x: Math.max(0, Math.min(left, view.width - size.width)),
    y: Math.max(0, Math.min(above ? at.y - size.height : at.y, view.height - size.height)),
  };
}

/**
 * The same menu at the pointer (a right-click on a row) or under a focused row (Shift+F10, the context-menu key).
 * It stays inside the window; Esc, a press outside or a pick closes it, and focus goes back to where it was.
 */
export function ContextMenu({ label, items, at, onClose, title, wide = false, above = false, opener }: {
  label: string; items: readonly MenuItem[]; at: { x: number; y: number }; onClose: () => void;
  /** A title line on top, when several things are chosen ("3 recordings", UX-22). */
  title?: string;
  /** Room for a long shortcut beside its words on one line (Record's Capture screen now, Ctrl+Alt+Shift+M). */
  wide?: boolean;
  /** Opens upwards from the point (`placeContextMenu`). */
  above?: boolean;
  /** The button that opens and closes it (the panel's status line): a press there is its own, not a press outside. */
  opener?: RefObject<HTMLElement | null>;
}) {
  const list = useRef<HTMLUListElement | null>(null);
  const back = useRef<HTMLElement | null>(document.activeElement as HTMLElement | null);
  const [place, setPlace] = useState(at);
  useLayoutEffect(() => {
    const el = list.current;
    if (!el) return;
    const box = el.getBoundingClientRect();
    setPlace(placeContextMenu({ at, size: box, view: { width: window.innerWidth, height: window.innerHeight }, rtl: rtl(el), above }));
  }, [at, above]);
  useEffect(() => {
    const away = (e: PointerEvent) => {
      if (!list.current?.contains(e.target as Node) && !opener?.current?.contains(e.target as Node)) onClose();
    };
    document.addEventListener("pointerdown", away);
    return () => document.removeEventListener("pointerdown", away);
  }, [onClose, opener]);
  // Closed by its own keys or a pick: focus then goes back to the row, which is no focus going elsewhere.
  const closed = useRef(false);
  const close = () => {
    closed.current = true;
    onClose();
    back.current?.focus();
  };
  return (
    <Layer from={back.current}>
      <MenuList label={label} items={items} className={`el-menu el-menu--context${wide ? " el-menu--wide" : ""}`} initial={0} listRef={list} title={title}
        style={{ left: place.x, top: place.y }}
        onBack={close} onLeave={close} onPick={(item) => { close(); item.onPick?.(); }}
        onAway={(to) => { if (!closed.current && !opener?.current?.contains(to)) onClose(); }} />
    </Layer>
  );
}

/**
 * A row's menu (ROW_MENU.md, flag row_menu_v2): one menu for the row's chevron, a right-click on the row, and Shift+F10
 * or the Menu key on it. Ours on every system (decision RM1), so it is drawn with the app's look, in right to left too,
 * and kept inside the window (placeRowMenu: under the chevron with their end edges lined up, or at the pointer; 8 px
 * from every edge; upwards and towards the start when there is no room; sub-menus the same way). Closes on Esc, a press
 * outside, a scroll of the page, the window losing focus, or a pick; arrow keys move and Enter picks; focus goes back to
 * the row (what had it when the menu opened).
 */
export function RowMenu({ label, items, from, onClose, title, search }: {
  label: string; items: readonly MenuItem[]; from: RowMenuFrom; onClose: () => void;
  /** A title line on top, when several rows are chosen ("3 recordings"). */
  title?: string;
  /** A search field on top of the list itself (L's Labels list, labels_v2). */
  search?: MenuSearch;
}) {
  const list = useRef<HTMLUListElement | null>(null);
  const back = useRef<HTMLElement | null>(document.activeElement as HTMLElement | null);
  const [place, setPlace] = useState<{ left: number; top: number; up: boolean; flipped: boolean; room?: number } | null>(null);
  useLayoutEffect(() => {
    const el = list.current;
    if (!el) return;
    const box = el.getBoundingClientRect();
    const size = { width: box.width, height: Math.max(box.height, el.scrollHeight) };
    setPlace(placeRowMenu({ from, size, view: { width: window.innerWidth, height: window.innerHeight }, rtl: rtl(back.current ?? el) }));
    // Placed once, where it opens.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const done = useRef(false);
  const shut = useRef(onClose);
  shut.current = onClose;
  useEffect(() => {
    const away = (e: Event) => {
      if (done.current || (e.target instanceof Node && list.current?.contains(e.target))) return;
      // A press on the chevron that opened it is the chevron's own: its click closes the menu (a toggle), not this.
      if (e.type === "pointerdown" && e.target instanceof Element && e.target.closest('[aria-haspopup="menu"][aria-expanded="true"]')) return;
      done.current = true;
      shut.current();
    };
    const blur = () => {
      if (done.current) return;
      done.current = true;
      shut.current();
    };
    document.addEventListener("pointerdown", away);
    document.addEventListener("scroll", away, true);
    window.addEventListener("blur", blur);
    return () => {
      document.removeEventListener("pointerdown", away);
      document.removeEventListener("scroll", away, true);
      window.removeEventListener("blur", blur);
    };
  }, []);
  const close = () => {
    done.current = true;
    onClose();
    back.current?.focus();
  };
  return (
    <Layer from={back.current}>
      <MenuList label={label} items={items} className="el-menu el-menu--context el-menu--row" initial={0} listRef={list} title={title}
        style={{ left: place?.left ?? 0, top: place?.top ?? 0, visibility: place ? undefined : "hidden" }}
        rowFlip={place?.flipped ?? false} room={place?.room} search={search}
        onBack={close} onLeave={close} onPick={(item) => { close(); item.onPick?.(); }}
        onAway={() => { if (!done.current) { done.current = true; onClose(); } }} />
    </Layer>
  );
}

/** Where a context menu opens for a keyboard user: under the start of the focused element (its right in right to left). */
export function menuPointFor(el: Element): { x: number; y: number } {
  const box = el.getBoundingClientRect();
  return { x: rtl(el) ? box.right - box.width / 4 : box.left + box.width / 4, y: box.bottom };
}

/** Where a button's menu opens beside it, level with its top (its left in right to left): Record in the rail (REC-01). */
export function menuPointBeside(el: Element): { x: number; y: number } {
  const box = el.getBoundingClientRect();
  return { x: rtl(el) ? box.left : box.right, y: box.top };
}

