// A file that is ready leaves the group Importing and stands in its day, all in one drawing. Without this the rows between the
// two places jumped; with it every row that changes its place goes there in one short movement, and the file goes from
// where it stood to where it stands. Nothing moves when nothing changed its place, nor with "reduce motion".
import { Component, type RefObject } from "react";

/** Long enough to see where a row goes, too short to wait for. */
const GLIDE_MS = 240;
const EASE = "cubic-bezier(0.2, 0, 0, 1)";
/** The queue's rows and headings, and the list's: the Library's, and a project's with its search over it. */
const PLACES = ".el-queue > .el-card, .el-way-part__head, .el-way-part__note, [data-way-id], .el-way-part > .el-list > li, .el-lib-list > li, .el-workspace-tools, .el-workspace-tools ~ .el-list > li";

type Places = { of: Map<Element, number>; files: Map<string, number> };
const idOf = (el: Element): string | null => el.getAttribute("data-way-id") ?? el.querySelector(":scope > [data-row-id]")?.getAttribute("data-row-id") ?? null;

/** Where the rows on screen are, by the row; a file's by its id too, as another row takes over from it. */
function placesIn(root: HTMLElement | null): Places {
  const places: Places = { of: new Map(), files: new Map() };
  for (const el of root?.querySelectorAll(PLACES) ?? []) {
    const { top, bottom } = el.getBoundingClientRect();
    if (top > window.innerHeight) break;
    if (bottom < 0) continue;
    places.of.set(el, top);
    const file = el.getAttribute("data-way-id") ?? (el.closest(".el-way-part") ? idOf(el) : null);
    if (file) places.files.set(file, top);
  }
  return places;
}

function glide(root: HTMLElement | null, before: Places) {
  for (const [el, top] of placesIn(root).of) {
    if (typeof el.animate !== "function") return;
    const id = idOf(el);
    const handed = before.of.has(el) ? undefined : id ? before.files.get(id) : undefined;
    const from = before.of.get(el) ?? handed;
    if (from === undefined) el.animate([{ opacity: 0 }, { opacity: 1 }], { duration: GLIDE_MS, easing: EASE });
    else if (Math.abs(from - top) >= 1) {
      const moving = el.animate([{ transform: `translateY(${from - top}px)` }, { transform: "none" }], { duration: GLIDE_MS, easing: EASE });
      // The file goes over the rows between its two places.
      if (handed !== undefined) {
        el.classList.add("el-way--over");
        moving.onfinish = moving.oncancel = () => el.classList.remove("el-way--over");
      }
    }
  }
}

const still = () => typeof window.matchMedia !== "function" || window.matchMedia("(prefers-reduced-motion: reduce)").matches;

/** Draws nothing; `on` names the files in the queue: when it changes, the rows under `root` go to their new places. */
export class Glide extends Component<{ root: RefObject<HTMLElement | null>; on: string }> {
  getSnapshotBeforeUpdate(was: { on: string }): Places | null {
    return was.on === this.props.on || still() ? null : placesIn(this.props.root.current);
  }

  componentDidUpdate(_was: unknown, _state: unknown, before: Places | null) {
    if (before) glide(this.props.root.current, before);
  }

  render() {
    return null;
  }
}
