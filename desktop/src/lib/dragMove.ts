// Moving recordings by dragging them onto a project or the Inbox in the sidebar (since v1.5). This uses pointer events,
// not the page's drag and drop: the window takes dropped files itself, and on Windows that switches the page's own drag
// and drop off. A row starts a drag once the pointer has moved a few pixels with the button down; drop targets are the
// elements carrying `data-drop-project` (a project's id, empty for the Inbox).
import { wordsIn, type Lang } from "../i18n";
import { holdSign, type Held } from "./pull";

/** How far the pointer moves before a press on a row becomes a drag. */
export const DRAG_THRESHOLD_PX = 6;
export const DROP_ATTRIBUTE = "data-drop-project";

/** What is being dragged: the recordings and the words on the card under the pointer. */
export interface RecordingDrag {
  ids: string[];
  label: string;
}

/** The drop target under a point: its element and project (null = the Inbox); null when there is none. */
export function dropTargetAt(x: number, y: number, doc: Document = document): { element: HTMLElement; projectId: string | null } | null {
  const hit = typeof doc.elementFromPoint === "function" ? doc.elementFromPoint(x, y) : null;
  const target = hit ? (hit.closest(`[${DROP_ATTRIBUTE}]`) as HTMLElement | null) : null;
  if (!target) return null;
  const value = target.getAttribute(DROP_ATTRIBUTE) ?? "";
  return { element: target, projectId: value === "" ? null : value };
}

/** "Moving “Kick-off”", "Moving 3 recordings", in the window's language or `lang` (the classic pages pass "en"). */
export function dragLabel(titles: readonly (string | null | undefined)[], lang?: Lang): string {
  const { t, tc } = wordsIn(lang);
  if (titles.length !== 1) return tc("Moving :count recording|Moving :count recordings", titles.length);
  return titles[0] ? t("Moving “:title”", { title: titles[0] }) : t("Moving “recording”");
}

let dragEnded = false;
let endings = 0;

/**
 * A release ends a drag: the click it makes is not a press on the row the drag started on (dragJustEnded). A release
 * sends its pointerup, mouseup and click in one task, so the mark lasts until that task is over rather than for a
 * stretch of time: however long the drop takes to draw, that click is not a press, and the next press always is.
 */
function releaseEndsDrag(): void {
  dragEnded = true;
  const ending = ++endings;
  setTimeout(() => {
    if (endings === ending) dragEnded = false;
  }, 0);
}

/**
 * Escape ended a drag with the button still down: the release that follows ends the press, so its click opens nothing
 * either. A press that comes first means that release went where the page did not hear it.
 */
function nextReleaseEndsDrag(view: Window): void {
  const stop = () => {
    view.removeEventListener("pointerup", onRelease, true);
    view.removeEventListener("pointercancel", stop, true);
    view.removeEventListener("pointerdown", stop, true);
  };
  const onRelease = () => {
    stop();
    releaseEndsDrag();
  };
  view.addEventListener("pointerup", onRelease, true);
  view.addEventListener("pointercancel", stop, true);
  view.addEventListener("pointerdown", stop, true);
}

/** True for the click that ends a drag (asked once): the row it started on must not open. */
export function dragJustEnded(): boolean {
  const ended = dragEnded;
  dragEnded = false;
  return ended;
}

/**
 * Watches a pointer pressed on a row. Past the threshold a card follows the pointer and the drop target under it is
 * marked (`drop-over`); releasing over a target calls `onDrop`, Escape or releasing elsewhere drops nothing. The click
 * of the release that ends it, after Escape too, is not a press on the row (dragJustEnded).
 */
export function beginRecordingDrag(
  start: { clientX: number; clientY: number; button: number; pointerId?: number },
  drag: () => RecordingDrag | null,
  onDrop: (ids: string[], projectId: string | null) => void,
  doc: Document = document,
): void {
  if (start.button !== 0) return;
  const view = doc.defaultView ?? window;
  let moving: RecordingDrag | null = null;
  let ghost: HTMLElement | null = null;
  let over: HTMLElement | null = null;
  let held: Held | null = null;
  // The list it comes from is no wrong place: the hand stays closed there, as over a place that takes it.
  const home = typeof doc.elementFromPoint === "function" ? doc.elementFromPoint(start.clientX, start.clientY)?.closest("ul, ol, table, [role=list], [role=listbox]") ?? null : null;
  const sign = (x: number, y: number) => {
    const hit = typeof doc.elementFromPoint === "function" ? doc.elementFromPoint(x, y) : null;
    return !hit || over || home?.contains(hit) ? "grabbing" : "no";
  };
  const mark = (target: HTMLElement | null) => {
    if (over === target) return;
    over?.classList.remove("drop-over");
    target?.classList.add("drop-over");
    over = target;
  };
  const finish = () => {
    view.removeEventListener("pointermove", onMove, true);
    view.removeEventListener("pointerup", onUp, true);
    view.removeEventListener("pointercancel", onCancel, true);
    view.removeEventListener("keydown", onKey, true);
    view.removeEventListener("blur", onLeave);
    mark(null);
    ghost?.remove();
    held?.end();
    doc.body.classList.remove("dragging-recordings");
  };
  const onMove = (e: PointerEvent) => {
    // The button was let go where the page did not hear it (over another window): nothing is dropped, ever.
    if (e.buttons === 0) {
      moving = null;
      finish();
      return;
    }
    if (!moving) {
      if (Math.hypot(e.clientX - start.clientX, e.clientY - start.clientY) < DRAG_THRESHOLD_PX) return;
      moving = drag();
      if (!moving || moving.ids.length === 0) {
        moving = null;
        finish();
        return;
      }
      ghost = doc.createElement("div");
      ghost.className = "drag-ghost";
      ghost.setAttribute("aria-hidden", "true");
      ghost.textContent = moving.label;
      doc.body.appendChild(ghost);
      doc.body.classList.add("dragging-recordings");
      held = holdSign("grabbing", { doc });
    }
    e.preventDefault();
    if (ghost) ghost.style.transform = `translate(${e.clientX + 14}px, ${e.clientY + 12}px)`;
    mark(dropTargetAt(e.clientX, e.clientY, doc)?.element ?? null);
    held?.show(sign(e.clientX, e.clientY));
  };
  const onUp = (e: PointerEvent) => {
    const target = moving ? dropTargetAt(e.clientX, e.clientY, doc) : null;
    const ids = moving?.ids ?? [];
    if (moving) releaseEndsDrag();
    finish();
    if (target && ids.length > 0) onDrop(ids, target.projectId);
  };
  const onCancel = () => finish();
  // The window was left in the middle of it (⌘Tab, Alt+Tab): nothing is dropped, and nothing of the pull stays.
  const onLeave = () => {
    moving = null;
    finish();
  };
  const onKey = (e: KeyboardEvent) => {
    if (e.key !== "Escape" || !moving) return;
    e.preventDefault();
    moving = null;
    finish();
    nextReleaseEndsDrag(view);
  };
  view.addEventListener("pointermove", onMove, true);
  view.addEventListener("pointerup", onUp, true);
  view.addEventListener("pointercancel", onCancel, true);
  view.addEventListener("keydown", onKey, true);
  view.addEventListener("blur", onLeave);
}

export const REORDER_ATTRIBUTE = "data-reorder-index";

/** The place under a point in a list being reordered: the index of the row (`data-reorder-index`) there, else null. */
export function reorderTargetAt(x: number, y: number, doc: Document = document): number | null {
  const hit = typeof doc.elementFromPoint === "function" ? doc.elementFromPoint(x, y) : null;
  const target = hit ? (hit.closest(`[${REORDER_ATTRIBUTE}]`) as HTMLElement | null) : null;
  const index = target ? Number(target.getAttribute(REORDER_ATTRIBUTE)) : NaN;
  return Number.isInteger(index) ? index : null;
}

/**
 * Reordering a list by dragging one of its rows (My views), with pointer events for the same reason as above. Past
 * the threshold the place under the pointer is told (`onOver`: the row it would go before, or null); letting go over
 * a place calls `onDrop` with it; Escape, or letting go elsewhere, moves nothing. The click that ends it is not a
 * press on the row (dragJustEnded).
 */
export function beginReorder(
  start: { clientX: number; clientY: number; button: number },
  onOver: (index: number | null) => void,
  onDrop: (index: number) => void,
  doc: Document = document,
): void {
  if (start.button !== 0) return;
  const view = doc.defaultView ?? window;
  let moving = false;
  let over: number | null = null;
  let held: Held | null = null;
  const finish = () => {
    view.removeEventListener("pointermove", onMove, true);
    view.removeEventListener("pointerup", onUp, true);
    view.removeEventListener("pointercancel", onCancel, true);
    view.removeEventListener("keydown", onKey, true);
    view.removeEventListener("blur", onLeave);
    held?.end();
    doc.body.classList.remove("dragging-views");
    if (over !== null) onOver(null);
  };
  const onMove = (e: PointerEvent) => {
    if (e.buttons === 0) {
      moving = false;
      finish();
      return;
    }
    if (!moving) {
      if (Math.hypot(e.clientX - start.clientX, e.clientY - start.clientY) < DRAG_THRESHOLD_PX) return;
      moving = true;
      doc.body.classList.add("dragging-views");
      held = holdSign("grabbing", { doc });
    }
    e.preventDefault();
    const at = reorderTargetAt(e.clientX, e.clientY, doc);
    if (at !== over) {
      over = at;
      onOver(at);
    }
  };
  const onUp = (e: PointerEvent) => {
    const at = moving ? reorderTargetAt(e.clientX, e.clientY, doc) : null;
    if (moving) releaseEndsDrag();
    finish();
    if (at !== null) onDrop(at);
  };
  const onCancel = () => finish();
  const onLeave = () => {
    moving = false;
    finish();
  };
  const onKey = (e: KeyboardEvent) => {
    if (e.key !== "Escape" || !moving) return;
    e.preventDefault();
    finish();
    moving = false;
    nextReleaseEndsDrag(view);
  };
  view.addEventListener("pointermove", onMove, true);
  view.addEventListener("pointerup", onUp, true);
  view.addEventListener("pointercancel", onCancel, true);
  view.addEventListener("keydown", onKey, true);
  view.addEventListener("blur", onLeave);
}
