// Reports the interactive parts of an overlay window ([data-hit] elements) to Rust in physical pixels, so
// the 30 Hz cursor poll can make everything else click-through.
//
// The overlay is bottom-anchored, so its buttons MOVE whenever the caption text wraps onto another line. Regions are
// therefore re-measured on every DOM change, resize and scroll (throttled to one measurement per frame) plus a slow
// safety timer, and each region is padded a few pixels so buttons are easy to hit. A stale region means clicks pass
// straight through.
import { useEffect } from "react";
import { api, type RectPx, type ResizeEdge } from "./ipc";

/** Extra hit area around each interactive element, in CSS pixels. */
export const HIT_PADDING = 6;

/** The [data-hit] rects in physical px. A resize handle ([data-edge]) is sent as it is, named by its edge: the core
 *  shows a Mac's resize arrows exactly over it (a Mac's floating window never shows the page's own cursor). Nothing in a
 *  window that faded out ([data-faded] on its root, the captions' auto-hide) counts: it is still laid out, but nobody
 *  sees it, so a click there is for the app under it. */
export function collectRegions(root: ParentNode, dpr: number, pad = 0): RectPx[] {
  return Array.from(root.querySelectorAll<HTMLElement>("[data-hit]"))
    .filter((el) => !el.closest("[data-faded]"))
    .map((el) => ({ r: el.getBoundingClientRect(), edge: el.dataset.edge as ResizeEdge | undefined }))
    .filter(({ r }) => r.width > 0 && r.height > 0)
    .map(({ r, edge }) => {
      const p = edge ? 0 : pad;
      const rect = { x: (r.left - p) * dpr, y: (r.top - p) * dpr, w: (r.width + 2 * p) * dpr, h: (r.height + 2 * p) * dpr };
      return edge ? { ...rect, edge } : rect;
    });
}

export function useHitRegions(deps: unknown[]): void {
  useEffect(() => {
    let last = "";
    let frame = 0;
    const report = () => {
      const dpr = window.devicePixelRatio || 1;
      const regions = collectRegions(document, dpr, HIT_PADDING);
      const key = JSON.stringify([regions, dpr]);
      if (key !== last) {
        last = key;
        api.setHitRegions(regions, dpr).catch(() => undefined);
      }
    };
    const schedule = () => {
      if (frame) return;
      frame = window.requestAnimationFrame(() => {
        frame = 0;
        report();
      });
    };
    report();
    // Every webview has ResizeObserver; a test environment that just removed its stand-in may not (an effect that ran
    // after the test ended failed the Intel Mac CI): the mutation observer, resize events and the safety timer remain.
    const resize = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(schedule);
    resize?.observe(document.body);
    const mutations = new MutationObserver(schedule);
    mutations.observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true });
    window.addEventListener("resize", schedule);
    // `scroll` does not bubble from scroll areas, so listen in the capture phase to see every one of them.
    document.addEventListener("scroll", schedule, { capture: true, passive: true });
    const safetyTimer = window.setInterval(report, 750);
    return () => {
      resize?.disconnect();
      mutations.disconnect();
      window.removeEventListener("resize", schedule);
      document.removeEventListener("scroll", schedule, { capture: true });
      window.clearInterval(safetyTimer);
      if (frame) window.cancelAnimationFrame(frame);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, deps);
}
