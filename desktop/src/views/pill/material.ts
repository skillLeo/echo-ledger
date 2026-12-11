// The pill's material (PILL-07, docs/v2/pill.md). Each element marked `data-material` (the pill, its open menu, a notice
// row) is a shape the core puts the Mac's HUD material under. The page draws a see-through veil over it only once the
// core says "hud"; until then, with Reduce transparency, on Windows or when the call fails, it draws the solid dark
// surface, so the pill is never see-through.
import { useEffect } from "react";
import type { Material, MaterialShape } from "../../lib/ipc";

/** The shapes to put the material under: each marked element's box and its corner radius, at most half its height. */
export function materialShapes(root: ParentNode = document): MaterialShape[] {
  const shapes: MaterialShape[] = [];
  root.querySelectorAll<HTMLElement>("[data-material]").forEach((el) => {
    const box = el.getBoundingClientRect();
    if (box.width <= 0 || box.height <= 0) return;
    const corner = parseFloat(getComputedStyle(el).borderTopLeftRadius) || 0; // the shapes are symmetric
    shapes.push({ x: box.left, y: box.top, width: box.width, height: box.height, radius: Math.min(corner, box.height / 2, box.width / 2) });
  });
  return shapes;
}

/** A marked shape's own opening or closing animation (a scale, a fade) that will end; a dot's endless pulse never counts. */
const moving = (a: Animation) => {
  const target = (a.effect as KeyframeEffect | null)?.target;
  return a.playState === "running" && target instanceof Element && target.hasAttribute("data-material")
    && a.effect?.getComputedTiming().endTime !== Infinity;
};

const same = (a: MaterialShape[], b: MaterialShape[]) =>
  a.length === b.length && a.every((s, i) => (["x", "y", "width", "height", "radius"] as const).every((k) => Math.abs(s[k] - b[i][k]) < 0.5));

/**
 * Keeps the core's material in step with the page's marked shapes and sets `data-material` on the root element, which
 * the pill's styles read. `apply` is the core call (`api.pillMaterial`). Shapes are sent once a frame at most, and only
 * when one changed; a marked shape's running opening or closing animation (or transition) sends its end, not every frame.
 */
export function usePillMaterial(apply: (shapes: MaterialShape[], viewport: [number, number]) => Promise<Material>) {
  useEffect(() => {
    const html = document.documentElement;
    html.dataset.material = html.dataset.material ?? "solid";
    let last: MaterialShape[] | null = null;
    let frame = 0;
    let stopped = false;
    const send = () => {
      frame = 0;
      if (stopped || document.getAnimations?.().some(moving)) {
        if (!stopped) frame = requestAnimationFrame(send);
        return;
      }
      const shapes = materialShapes();
      if (last && same(last, shapes)) return;
      last = shapes;
      apply(shapes, [window.innerWidth, window.innerHeight])
        .then((m) => { if (!stopped) html.dataset.material = m === "hud" ? "hud" : "solid"; })
        .catch(() => { if (!stopped) html.dataset.material = "solid"; });
    };
    const soon = () => { if (!frame) frame = requestAnimationFrame(send); };
    const sizes = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(soon);
    const watch = () => document.querySelectorAll("[data-material]").forEach((el) => sizes?.observe(el));
    const marks = new MutationObserver(() => { watch(); soon(); });
    marks.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ["data-material", "class", "dir"] });
    watch();
    window.addEventListener("resize", soon);
    document.addEventListener("transitionend", soon);
    document.addEventListener("animationend", soon);
    // Reduce transparency can change while the pill shows: ask again when the page comes back into view.
    const again = () => { last = null; soon(); };
    document.addEventListener("visibilitychange", again);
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
    };
  }, [apply]);
}
