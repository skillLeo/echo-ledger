// What the captions window and the Call Assistant card need from the core to be small by default (ui_compact_floating):
// the size they have, whether the pointer is over them (they never take focus, so the core watches the pointer), and a
// way to ask for another size. The core keeps the size and place per display; the page keeps nothing of its own.
//
// The bridge is a parameter, so the pages pass the core's commands (lib/ipc.ts) and the tests pass their own.
import { useCallback, useEffect, useRef, useState } from "react";
import { useIdleDim, type FloatSize } from "./compactFloating";

export interface FloatingBridge {
  /** The window's saved size (null: a dragged size). */
  state(): Promise<{ size: FloatSize | null }>;
  /** Ask for a size: the core resizes the window from its nearest corner, saves it, and answers with `onSize`. */
  setSize(size: FloatSize, urdu: boolean): Promise<void>;
  /** The pointer came over the window's body or tab (true) or left it (false). Returns the unsubscribe. */
  onPointer(listener: (inside: boolean) => void): Promise<() => void>;
  /** The size changed another way: a shortcut, a dragged corner (null), a size the core had to change. */
  onSize(listener: (size: FloatSize | null) => void): Promise<() => void>;
}

export interface FloatingFrame {
  size: FloatSize | null;
  /** The tab shows: the pointer is over the window, or the keyboard is in it. */
  shown: boolean;
  dimmed: boolean;
  setSize: (size: FloatSize) => void;
  /** For the window's root: keyboard focus inside shows the tab too. */
  focusProps: { onFocus: () => void; onBlur: (e: { currentTarget: Element; relatedTarget: Element | null }) => void };
}

/**
 * The frame's state for one window. `urdu`: the window's text is Urdu, which makes small captions taller (the core
 * is told again when it changes). `wake`: something new to read (a new answer) brings a dimmed window back.
 */
export function useFloatingFrame(bridge: FloatingBridge, { urdu = false, wake }: { urdu?: boolean; wake?: unknown } = {}): FloatingFrame {
  const [size, setSizeNow] = useState<FloatSize | null>("S");
  const [inside, setInside] = useState(false);
  const [focused, setFocused] = useState(false);
  const sizeRef = useRef(size);
  sizeRef.current = size;
  const bridgeRef = useRef(bridge);
  bridgeRef.current = bridge;

  useEffect(() => {
    let live = true;
    const offs: Promise<() => void>[] = [
      bridge.onPointer((now) => live && setInside(now)),
      bridge.onSize((now) => live && setSizeNow(now)),
    ];
    bridge.state().then((s) => live && setSizeNow(s.size), () => undefined);
    return () => {
      live = false;
      for (const off of offs) off.then((f) => f(), () => undefined);
    };
    // One subscription per window: a new bridge object on each render must not subscribe again.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // The language changed while the window is S or M: the core gives it the height for whole lines of that script.
  const firstUrdu = useRef(true);
  useEffect(() => {
    if (firstUrdu.current) { firstUrdu.current = false; return; }
    const now = sizeRef.current;
    if (now === "S" || now === "M") bridgeRef.current.setSize(now, urdu).catch(() => undefined);
  }, [urdu]);

  const setSize = useCallback((next: FloatSize) => {
    const before = sizeRef.current;
    if (next === before) return;
    setSizeNow(next);
    // The core said no (the window closed, the flag went off): the size it has stays.
    bridgeRef.current.setSize(next, urdu).catch(() => setSizeNow(before));
  }, [urdu]);

  const shown = inside || focused;
  const dimmed = useIdleDim(shown, wake);
  const focusProps = {
    onFocus: () => setFocused(true),
    onBlur: (e: { currentTarget: Element; relatedTarget: Element | null }) => {
      if (!e.relatedTarget || !e.currentTarget.contains(e.relatedTarget)) setFocused(false);
    },
  };
  return { size, shown, dimmed, setSize, focusProps };
}
