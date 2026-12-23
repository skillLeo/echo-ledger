// The pill's material (PILL-07, docs/v2/pill.md). Each element marked `data-material` (the pill, its open menu, a notice
// row) is a shape the core puts the Mac's HUD material under (on Windows 11, the system's blur). A shape draws the
// see-through veil only once the core has put the material under it where it is now (`data-material-on`, set from the
// core's answer); a new shape, or one that moved or changed size, draws the solid dark surface until then. With Reduce
// transparency (Transparency effects off), on Windows 10 or when the call fails, every shape stays solid, so the pill is
// never see-through.
import { useEffect } from "react";
import type { Material, MaterialShape } from "../../lib/ipc";

type Box = { x: number; y: number; width: number; height: number };

/**
 * Where an element ends up once its own opening transform (a scale from its middle, a slide in) is done: the drawn box
 * with that transform taken back out. So a shape is sent where it will be at the start of its animation, not at its end.
 * A turn or a 3D transform is left as drawn.
 */
function settledBox(el: HTMLElement): Box {
  const box = el.getBoundingClientRect();
  const drawn = { x: box.left, y: box.top, width: box.width, height: box.height };
  const style = getComputedStyle(el);
  const m = /^matrix\(([^)]+)\)$/.exec(style.transform ?? "")?.[1].split(",").map(Number);
  if (!m || m.length !== 6 || m.some(Number.isNaN) || m[1] !== 0 || m[2] !== 0 || m[0] <= 0 || m[3] <= 0) return drawn;
  const [a, , , d, e, f] = m;
  const [ox = 0, oy = 0] = (style.transformOrigin ?? "").split(" ").map((v) => parseFloat(v) || 0);
  // Drawn = layout + origin·(1 − scale) + slide, on each axis, with the origin inside the element's own box.
  return { x: box.left - ox * (1 - a) - e, y: box.top - oy * (1 - d) - f, width: box.width / a, height: box.height / d };
}

function shapeOf(el: HTMLElement): MaterialShape | null {
  const box = settledBox(el);
  if (box.width <= 0 || box.height <= 0) return null;
  const corner = parseFloat(getComputedStyle(el).borderTopLeftRadius) || 0; // the shapes are symmetric
  return { ...box, radius: Math.min(corner, box.height / 2, box.width / 2) };
}

/**
 * The elements marked `data-material`, never the page's root: `<html data-material>` only says which surface the page
 * draws ("hud" or "solid"), and its box is the whole window, so named as a shape it put the material over all of it.
 */
function markedElements(root: ParentNode = document): HTMLElement[] {
  return Array.from(root.querySelectorAll<HTMLElement>("[data-material]")).filter((el) => el !== document.documentElement);
}

function marked(root: ParentNode = document): { el: HTMLElement; shape: MaterialShape }[] {
  const found: { el: HTMLElement; shape: MaterialShape }[] = [];
  markedElements(root).forEach((el) => {
    const shape = shapeOf(el);
    if (shape) found.push({ el, shape });
  });
  return found;
}

/** The shapes to put the material under: each marked element's settled box and its corner radius, at most half its
 * height. */
export function materialShapes(root: ParentNode = document): MaterialShape[] {
  return marked(root).map((m) => m.shape);
}

const KEYS = ["x", "y", "width", "height", "radius"] as const;
const near = (a: MaterialShape, b: MaterialShape) => KEYS.every((k) => Math.abs(a[k] - b[k]) < 0.5);
const same = (a: MaterialShape[], b: MaterialShape[]) => a.length === b.length && a.every((s, i) => near(s, b[i]));

/**
 * Keeps the core's material in step with the page's marked shapes and the window's size, and marks each shape the core
 * has put the material under (`data-material-on`, which the pill's styles read; `data-material` on the root says
 * whether the material is there at all). `apply` is the core call (`api.pillMaterial`); `onChanged` hears the core say
 * Reduce transparency changed. Shapes are sent once a frame at most, one call at a time so the core applies them in
 * order, and only when a shape or the window's size changed.
 */
export function usePillMaterial(
  apply: (shapes: MaterialShape[], viewport: [number, number]) => Promise<Material>,
  onChanged?: (cb: () => void) => Promise<() => void>,
) {
  useEffect(() => {
    const html = document.documentElement;
    html.dataset.material = html.dataset.material ?? "solid";
    let last: { shapes: MaterialShape[]; viewport: [number, number] } | null = null;
    /** What the core last put the material under, per element. */
    const under = new WeakMap<Element, MaterialShape>();
    let frame = 0;
    let stopped = false;
    let busy = false;
    let waiting = false;
    /** The core's answer for `last`: "hud" means the material is under those shapes now. */
    let answered: Material = "solid";
    /** Bumped when Reduce transparency changes: an answer asked for before it counts as "solid". */
    let generation = 0;
    const off = (el: Element) => { under.delete(el); el.removeAttribute("data-material-on"); };
    const send = () => {
      frame = 0;
      if (stopped) return;
      if (busy) { waiting = true; return; }
      // A shape no longer marked (a menu on its way out) has no material under it any more.
      document.querySelectorAll("[data-material-on]:not([data-material])").forEach(off);
      const now = marked();
      const shapes = now.map((m) => m.shape);
      const viewport: [number, number] = [window.innerWidth, window.innerHeight];
      if (last && last.viewport[0] === viewport[0] && last.viewport[1] === viewport[1] && same(last.shapes, shapes)) {
        // Nothing to send: the material is already under these boxes. A shape that moved and came back, or one
        // replaced by another with the same box, has it under it again.
        if (answered === "hud") {
          for (const { el, shape } of now) {
            under.set(el, shape);
            el.setAttribute("data-material-on", "");
          }
        }
        return;
      }
      last = { shapes, viewport };
      answered = "solid";
      // A new shape, or one that moved or changed size, draws the solid surface until the material is under it.
      for (const { el, shape } of now) {
        const was = under.get(el);
        if (!was || !near(was, shape)) off(el);
      }
      busy = true;
      const asked = generation;
      apply(shapes, viewport)
        .then((m): Material => (m === "hud" && asked === generation ? "hud" : "solid"), (): Material => "solid")
        .then((m) => {
          busy = false;
          if (stopped) return;
          answered = m;
          html.dataset.material = m;
          for (const { el, shape } of now) {
            const here = el.isConnected && el.hasAttribute("data-material") ? shapeOf(el) : null;
            if (m === "hud" && here && near(here, shape)) {
              under.set(el, shape);
              el.setAttribute("data-material-on", "");
            } else off(el);
          }
          if (waiting) { waiting = false; soon(); }
        });
    };
    const soon = () => { if (!frame && !stopped) frame = requestAnimationFrame(send); };
    const sizes = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(soon);
    const watched = new Set<Element>();
    const watch = () => {
      for (const el of watched) {
        if (!el.isConnected || !el.hasAttribute("data-material")) { sizes?.unobserve(el); watched.delete(el); }
      }
      markedElements().forEach((el) => {
        if (!watched.has(el)) { sizes?.observe(el); watched.add(el); }
      });
    };
    const marks = new MutationObserver(() => { watch(); soon(); });
    marks.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ["data-material", "class", "dir"] });
    watch();
    window.addEventListener("resize", soon);
    document.addEventListener("transitionend", soon);
    document.addEventListener("animationend", soon);
    // Back into view: ask again (Reduce transparency may have changed while it was hidden).
    const again = () => { last = null; soon(); };
    document.addEventListener("visibilitychange", again);
    // The core says Reduce transparency was turned on or off: every shape is solid until the core answers again.
    const changed = () => { generation += 1; document.querySelectorAll("[data-material-on]").forEach(off); again(); };
    const unlisten = onChanged?.(changed).catch(() => undefined);
    soon();
    return () => {
      stopped = true;
      if (frame) cancelAnimationFrame(frame);
      sizes?.disconnect();
      marks.disconnect();
      window.removeEventListener("resize", soon);
      document.removeEventListener("transitionend", soon);
      document.removeEventListener("animationend", soon);
      document.removeEventListener("visibilitychange", again);
      void unlisten?.then((un) => un?.()).catch(() => undefined);
    };
  }, [apply, onChanged]);
}
