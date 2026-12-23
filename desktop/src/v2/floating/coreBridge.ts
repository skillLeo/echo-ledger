// The core's side of the in-call windows' frame (flag ui_compact_floating): their size, the pointer over them and the
// place of their toolbar tab, through the commands and events of overlay/floating.rs. The captions window and the
// Call Assistant card each use it; the tests give useFloatingFrame a bridge of their own.
import { useEffect, useLayoutEffect, useState, type RefObject } from "react";
import { api, listenTo } from "../../lib/ipc";
import type { FloatingBridge } from "./useFloatingFrame";
import type { FloatSize } from "./compactFloating";

/** The S, M and L keys from the settings' shortcuts (an empty one: none). */
export function sizeKeysOf(shortcuts: Record<string, string> | undefined): Partial<Record<FloatSize, string>> {
  const keys: Partial<Record<FloatSize, string>> = {};
  if (shortcuts?.small_window) keys.S = shortcuts.small_window;
  if (shortcuts?.medium_window) keys.M = shortcuts.medium_window;
  if (shortcuts?.large_window) keys.L = shortcuts.large_window;
  return keys;
}

/** The keys' names in the tab's tips follow the system: a Mac's symbols, Ctrl and Alt elsewhere. */
export const floatingPlatform = () => (typeof navigator !== "undefined" && /mac/i.test(navigator.platform || navigator.userAgent) ? "macos" : "windows");

/** The S, M and L keys as set now, for a window that doesn't read the settings already (`on`: it is small by default). */
export function useSizeKeys(on: boolean): Partial<Record<FloatSize, string>> {
  const [keys, setKeys] = useState<Partial<Record<FloatSize, string>>>({});
  useEffect(() => {
    if (!on) return;
    let alive = true;
    let changed = false;
    api.settings().then((s) => alive && !changed && setKeys(sizeKeysOf(s.shortcuts))).catch(() => undefined);
    const un = listenTo("settings:changed", (s) => {
      changed = true;
      setKeys(sizeKeysOf(s.shortcuts));
    });
    return () => {
      alive = false;
      un.then((f) => f()).catch(() => undefined);
    };
  }, [on]);
  return keys;
}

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
