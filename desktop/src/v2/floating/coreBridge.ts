// The core's side of the in-call windows' frame (flag ui_compact_floating): their size, the pointer over them and the
// place of their toolbar tab, through the commands and events of overlay/floating.rs. The captions window and the
// Call Assistant card each use it; the tests give useFloatingFrame a bridge of their own.
import { useLayoutEffect, type RefObject } from "react";
import { api, listenTo } from "../../lib/ipc";
import type { FloatingBridge } from "./useFloatingFrame";

/** The bridge for this window. `urdu`: its text is Urdu now, so the saved size is read at that script's height. */
export function coreFloating(urdu: boolean): FloatingBridge {
  return {
    state: () => api.floatingState(urdu).then((news) => ({ size: news.size })),
    setSize: (size, inUrdu) => api.floatingSize(size, inUrdu).then(() => undefined),
    onPointer: (listener) => listenTo("floating:pointer", (news) => listener(!!news?.inside)),
    onSize: (listener) => listenTo("floating:size", (news) => listener(news?.size ?? null)),
  };
}

/**
 * Tells the core where the tab is drawn (CSS px in the window), whenever it moves or changes size, so the pointer over
 * it counts as over the window. Rounded out to whole pixels; nothing is sent again for the same rect.
 */
export function useTabRect(tab: RefObject<HTMLElement | null>, on: boolean): void {
  useLayoutEffect(() => {
    const el = tab.current;
    if (!on || !el) return;
    let last = "";
    const send = () => {
      const r = el.getBoundingClientRect();
      const x = Math.floor(r.left);
      const y = Math.floor(r.top);
      const rect = [x, y, Math.ceil(r.right) - x, Math.ceil(r.bottom) - y];
      const key = rect.join(",");
      if (key === last || rect[2] <= 0 || rect[3] <= 0) return;
      last = key;
      api.floatingTabRect(rect[0], rect[1], rect[2], rect[3]).catch(() => undefined);
    };
    send();
    const watch = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(send);
    watch?.observe(el);
    window.addEventListener("resize", send);
    return () => {
      watch?.disconnect();
      window.removeEventListener("resize", send);
    };
  }, [tab, on]);
}
