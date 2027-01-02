// Customize mode on the rail (contract 2.0.0-cg "Clients"; the owner's spec: like a phone's home-screen edit). Each item
// shows a handle and an eye (shown or hidden); Record, Settings and the account show a lock. A floating bar says
// "Customize sidebar · Move up · Move down · Reset · Done". Drag an item with the mouse or the trackpad (a clear drop
// line, the others making room), or select one and use Move up and Move down, Alt+↑ and Alt+↓; Space shows or hides
// it. Done, Esc or a press outside saves with one PUT; Undo for 6 seconds then puts back what was there (one PUT).
// Reset asks first, then sends `{"reset": true}`. Hidden items stay in the list here, dimmed, so they can be shown
// again. Motion 150 ms, none with reduced motion (the CSS). Dragging is never the only way (SB6).
import { useEffect, useLayoutEffect, useRef, useState, type CSSProperties, type KeyboardEvent, type PointerEvent as ReactPointerEvent, type RefObject } from "react";
import { Button, Icon, Icons } from "../components";
import type { IconType } from "../components/Button";
import { Layer } from "../components/Menu";
import { Toast, ToastRegion } from "../components/Toast";
import { confirmAction } from "../../lib/confirm";
import { isolate, isRtl, t } from "../../i18n";
import { middleItems, movedBy, movedTo, sameOrder, toggledHidden, withDrawnOrder, type SidebarLayout } from "../../lib/sidebar";
import { overPage } from "../../lib/overPage";
import { holdSign } from "../../lib/pull";
import { customizeSidebar, saveSidebar } from "./sidebarStore";
import { entryName, railName, type RailEntry } from "./NavRail";

/** Undo's time on screen after Done (the owner's 6 seconds). */
export const UNDO_MS = 6000;
/** Keys inside words read left to right in every language ("Alt+↑", never "↑+Alt" in Urdu). */
const keysIn = (keys: string) => (isRtl() ? isolate(keys) : keys);
/** How far the pointer moves before a press becomes a drag (a press that doesn't move selects). */
const DRAG_FROM = 4;

/** What Done saved over: Undo sends it back. */
export type SidebarBefore = { order: string[]; hidden: string[] };

/** "Library, shown, 2 of 8": what assistive tools hear for an item in Customize mode and in Settings. */
export function editName(name: string, hidden: boolean, at: number, of: number): string {
  return t(hidden ? ":name, hidden, :n of :total" : ":name, shown, :n of :total", { name, n: String(at + 1), total: String(of) });
}

/** "Library moved, 3 of 8", said after a move. */
export const movedWords = (name: string, at: number, of: number) => t(":name moved, :n of :total", { name, n: String(at + 1), total: String(of) });

/** Reset's question (Customize mode's Reset and Settings' Reset sidebar to default): true to go ahead. */
export const askResetSidebar = () => confirmAction({ title: t("Put the sidebar back to the original order and show all items?"), confirm: t("Reset") });

/** How far another item moves while one is dragged from `from` to `to` (j: its index among the others). */
export function shiftOf(j: number, from: number, to: number, each: number): number {
  const was = j < from ? j : j + 1;
  const will = j < to ? j : j + 1;
  return (will - was) * each;
}

/**
 * Dragging a list's items by pointer (the rail's items, Settings' rows): a press, then a move past 4 px; the others make
 * room (shiftOf) and a line shows where it goes; on release `onDrop(id, index)`. The items carry `data-entry={id}` in
 * `box`, all of one height. A press that doesn't move is no drag (a click selects).
 */
export function useListDrag<T extends string>(box: RefObject<HTMLElement | null>, list: readonly T[], onDrop: (id: T, to: number) => void, handle?: string) {
  const [drag, setDrag] = useState<{ id: T; dy: number; to: number; each: number } | null>(null);
  const press = useRef<{ id: T; y: number; pointer: number } | null>(null);
  const items = () => [...(box.current?.querySelectorAll<HTMLElement>("[data-entry]") ?? [])];
  const bind = (id: T) => ({
    onPointerDown: (e: ReactPointerEvent<HTMLElement>) => {
      if (e.button !== 0 || (e.target as Element).closest(".el-rail__eye") || (handle && !(e.target as Element).closest(handle))) return;
      press.current = { id, y: e.clientY, pointer: e.pointerId };
    },
    onPointerMove: (e: ReactPointerEvent<HTMLElement>) => {
      const p = press.current;
      if (!p || p.pointer !== e.pointerId) return;
      const dy = e.clientY - p.y;
      if (!drag && Math.abs(dy) < DRAG_FROM) return;
      if (!drag) holdSign("grabbing", { press: e.nativeEvent, take: e.currentTarget });
      const all = items();
      const each = all[0]?.getBoundingClientRect().height || 1;
      const from = list.indexOf(p.id);
      // Where it goes: after every other item whose middle (as drawn before the drag) is above the pointer.
      const to = all.filter((el) => el.dataset.entry !== p.id).filter((el, j) => {
        const r = el.getBoundingClientRect();
        return r.top - (drag ? shiftOf(j, from, drag.to, each) : 0) + r.height / 2 < e.clientY;
      }).length;
      setDrag({ id: p.id, dy, to, each });
    },
    onPointerUp: (e: ReactPointerEvent<HTMLElement>) => {
      const p = press.current;
      press.current = null;
      if (!p || p.pointer !== e.pointerId || !drag) return;
      setDrag(null);
      onDrop(drag.id, drag.to);
    },
    onPointerCancel: () => {
      press.current = null;
      setDrag(null);
    },
  });
  const from = drag ? list.indexOf(drag.id) : -1;
  /** The item's place while dragging: the lifted one follows the pointer, the others make room. */
  const styleOf = (id: T, i: number): CSSProperties | undefined => {
    if (!drag) return undefined;
    if (id === drag.id) return { transform: `translateY(${drag.dy}px)` };
    return { transform: `translateY(${shiftOf(i < from ? i : i - 1, from, drag.to, drag.each)}px)` };
  };
  return { drag, bind, styleOf, lineTop: drag ? drag.to * drag.each : null };
}

/**
 * The rail's places box in Customize mode, and the floating bar. `available`: the items this app draws now (Help not
 * in a short window, Coach only with Live Assist); the others keep their places in the order.
 */
export function SidebarEditor({ layout, available, icons, onSaved }: {
  layout: SidebarLayout; available: readonly RailEntry[]; icons: Record<RailEntry, IconType>;
  /** Done saved a change: the layout from before, for Undo. */
  onSaved: (before: SidebarBefore) => void;
}) {
  const [drawn, setDrawn] = useState<RailEntry[]>(() => middleItems(layout, available));
  const [hidden, setHidden] = useState<string[]>(() => [...layout.hidden]);
  const [selected, setSelected] = useState<RailEntry | null>(null);
  const [said, setSaid] = useState("");
  const box = useRef<HTMLDivElement>(null);
  const bar = useRef<HTMLDivElement>(null);
  const focusAfter = useRef<RailEntry | null>(null);
  // Reset's question is open: Esc and a press there are its own.
  const asking = useRef(false);
  // The latest draft for the listeners below.
  const now = useRef({ drawn, hidden, layout });
  now.current = { drawn, hidden, layout };

  const done = () => {
    const { drawn: d, hidden: h, layout: l } = now.current;
    const order = withDrawnOrder(l.order, d);
    customizeSidebar(false);
    if (sameOrder(order, l.order) && h.length === l.hidden.length && h.every((id) => l.hidden.includes(id))) return;
    const before = { order: [...l.order], hidden: [...l.hidden] };
    void saveSidebar({ order, hidden: h }).then((kept) => { if (kept) onSaved(before); });
  };
  const doneRef = useRef(done);
  doneRef.current = done;

  // Esc anywhere and a press outside the rail and the bar: Done.
  useEffect(() => {
    const away = (e: PointerEvent) => {
      const target = e.target instanceof Element ? e.target : null;
      if (!target || asking.current) return;
      if (box.current?.closest(".el-rail")?.contains(target) || bar.current?.contains(target) || target.closest('[role="dialog"], [role="alertdialog"], [role="menu"]')) return;
      doneRef.current();
    };
    const esc = (e: globalThis.KeyboardEvent) => {
      if (e.key !== "Escape" || e.defaultPrevented || asking.current || overPage()) return;
      e.preventDefault();
      doneRef.current();
    };
    document.addEventListener("pointerdown", away, true);
    document.addEventListener("keydown", esc);
    return () => {
      document.removeEventListener("pointerdown", away, true);
      document.removeEventListener("keydown", esc);
    };
  }, []);

  // Focus stays on the item that moved (it is drawn again in its new place).
  useLayoutEffect(() => {
    const id = focusAfter.current;
    focusAfter.current = null;
    if (id) box.current?.querySelector<HTMLElement>(`[data-entry="${id}"]`)?.focus();
  });

  const place = (id: RailEntry, next: RailEntry[]) => {
    setSelected(id);
    if (sameOrder(next, drawn)) return;
    setDrawn(next);
    focusAfter.current = id;
    setSaid(movedWords(entryName(id), next.indexOf(id), next.length));
  };
  const move = (id: RailEntry, by: number) => place(id, movedBy(drawn, id, by) as RailEntry[]);
  const toggle = (id: RailEntry) => {
    const next = toggledHidden(hidden, id);
    setSelected(id);
    setHidden(next);
    setSaid(next.includes(id) ? t(":name hidden. It stays in More.", { name: entryName(id) }) : t(":name shown", { name: entryName(id) }));
  };
  const { drag, bind, styleOf, lineTop } = useListDrag(box, drawn, (id, to) => place(id, movedTo(drawn, id, to) as RailEntry[]));

  const keys = (e: KeyboardEvent<HTMLButtonElement>, id: RailEntry) => {
    if (e.altKey && (e.key === "ArrowUp" || e.key === "ArrowDown")) {
      // Up and down in every language: the rail is a column.
      e.preventDefault();
      e.stopPropagation();
      move(id, e.key === "ArrowUp" ? -1 : 1);
    } else if (e.key === " " && !e.altKey && !e.ctrlKey && !e.metaKey) {
      e.preventDefault();
      toggle(id);
    }
  };

  const reset = async () => {
    asking.current = true;
    const yes = await askResetSidebar();
    asking.current = false;
    if (!yes) return;
    void saveSidebar({ reset: true });
    const back = { ...layout, order: [...layout.default.order], hidden: [...layout.default.hidden] };
    setDrawn(middleItems(back, available));
    setHidden(back.hidden);
    setSelected(null);
    setSaid(t("The sidebar is back to the original order, with every item shown."));
  };

  return (
    <>
      <div ref={box} className={`el-rail__edit${drag ? " el-rail__edit--dragging" : ""}`} role="group" aria-label={t("Customize sidebar")} data-testid="sidebar-edit">
        {drawn.map((id, i) => {
          const off = hidden.includes(id);
          return (
            <button key={id} type="button" data-entry={id}
              className={`el-rail__item el-rail__item--edit${off ? " el-rail__item--off" : ""}${selected === id ? " el-rail__item--chosen" : ""}${drag?.id === id ? " el-rail__item--lifted" : ""}`}
              aria-label={editName(entryName(id), off, i, drawn.length)} aria-description={t("Space shows or hides it. :up and :down move it.", { up: keysIn("Alt+↑"), down: keysIn("Alt+↓") })}
              aria-pressed={selected === id} style={styleOf(id, i)} onClick={() => setSelected(id)} onKeyDown={(e) => keys(e, id)} {...bind(id)}>
              <span className="el-rail__grip" data-ptr="grab" aria-hidden="true"><Icon icon={Icons.GripIcon} /></span>
              <span className="el-rail__icon">
                <Icon icon={icons[id]} size="md" />
                {/* The eye: a press shows or hides it (Space from the keyboard; the item's name says which). */}
                <span className={`el-rail__eye${off ? " el-rail__eye--off" : ""}`} data-ptr="click" aria-hidden="true" title={off ? t("Show") : t("Hide")}
                  onClick={(e) => { e.stopPropagation(); toggle(id); }}>
                  <Icon icon={off ? Icons.EyeOffIcon : Icons.EyeIcon} />
                </span>
              </span>
              <span className="el-rail__label" aria-hidden="true">{railName(id)}</span>
            </button>
          );
        })}
        {lineTop !== null && <span className="el-rail__drop" aria-hidden="true" data-testid="sidebar-drop" style={{ insetBlockStart: `${lineTop}px` }} />}
      </div>
      {/* Its own layer, out of the rail: the rail's one Tab stop (railKeys) is for its items; the bar has its own. */}
      <Layer from={typeof document === "undefined" ? null : document.querySelector(".el-rail")}>
        <div ref={bar} className="el-customize-bar" role="toolbar" aria-label={t("Customize sidebar")} data-testid="customize-bar">
          <span className="el-customize-bar__title">{t("Customize sidebar")}</span>
          <Button size="sm" variant="quiet" icon={Icons.ArrowUpIcon} aria-label={selected ? t("Move :name up", { name: entryName(selected) }) : t("Move up")}
            title={t("Move up (:keys)", { keys: keysIn("Alt+↑") })} disabled={!selected || drawn.indexOf(selected) <= 0} onClick={() => selected && move(selected, -1)} />
          <Button size="sm" variant="quiet" icon={Icons.ArrowDownIcon} aria-label={selected ? t("Move :name down", { name: entryName(selected) }) : t("Move down")}
            title={t("Move down (:keys)", { keys: keysIn("Alt+↓") })} disabled={!selected || drawn.indexOf(selected) === drawn.length - 1} onClick={() => selected && move(selected, 1)} />
          <span className="el-customize-bar__line" aria-hidden="true" />
          <Button size="sm" variant="quiet" onClick={() => void reset()}>{t("Reset")}</Button>
          <Button size="sm" variant="primary" onClick={done}>{t("Done")}</Button>
        </div>
        <span className="el-visually-hidden" role="status" aria-live="polite">{said}</span>
      </Layer>
    </>
  );
}

/** After Done: "Sidebar saved" with Undo for 6 seconds, which puts back the layout from before as one PUT. */
export function SidebarUndo({ before, onClose }: { before: SidebarBefore | null; onClose: () => void }) {
  return (
    <ToastRegion label={t("Sidebar")}>
      {before && (
        <Toast message={t("Sidebar saved")} actionLabel={t("Undo")} duration={UNDO_MS} onClose={onClose}
          onAction={() => void saveSidebar({ order: before.order, hidden: before.hidden })} />
      )}
    </ToastRegion>
  );
}
