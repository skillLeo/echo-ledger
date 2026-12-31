// The after-call card's one menu, on a right-click (or the keyboard's menu key) on any of its looks: Reset position, as
// the captions, the Live Assist card and the dictation capsule have it. The card forgets where it was dragged and goes
// back beside the pill (overlay/place.rs); its calls are not touched. The card's time waits while the menu is open (only a call
// that was not recorded goes after its own 15 s all the same: nothing hangs on it). A pick,
// Esc, a press beside it or the card going closes it.
import { useEffect, useLayoutEffect, useRef, useState } from "react";
import { api } from "../../lib/ipc";
import { t } from "../../i18n";

/** Where the menu was asked for, in the window's CSS px. */
export type MenuSpot = { x: number; y: number };

/** The room it keeps from the window's edges. */
const EDGE_PX = 4;

export function CardMenu({ at, onClose }: { at: MenuSpot; onClose: () => void }) {
  const menu = useRef<HTMLDivElement>(null);
  const item = useRef<HTMLButtonElement>(null);
  const [spot, setSpot] = useState(at);

  // Whole inside the window, which is little larger than the card.
  useLayoutEffect(() => {
    const size = menu.current?.getBoundingClientRect();
    const inside = (from: number, length: number, room: number) => Math.max(EDGE_PX, Math.min(from, room - length - EDGE_PX));
    setSpot({ x: inside(at.x, size?.width ?? 0, window.innerWidth), y: inside(at.y, size?.height ?? 0, window.innerHeight) });
  }, [at]);

  // The menu lies beside the card, so the mouse on it has left the card: the core holds the card's time until it closes.
  // Before the focus moves, so the card's own hold passes to the menu and back with no gap.
  useEffect(() => {
    void api.callCardMenu(true).catch(() => undefined);
    return () => void api.callCardMenu(false).catch(() => undefined);
  }, []);

  // The keyboard goes to its item, and back to where it was once the menu closes.
  useEffect(() => {
    const before = document.activeElement;
    item.current?.focus({ preventScroll: true });
    return () => {
      if (before instanceof HTMLElement && before !== document.body && before.isConnected) before.focus({ preventScroll: true });
    };
  }, []);

  useEffect(() => {
    // Heard before the card hears it: this Esc closes the menu only, the next one the card.
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== "Escape") return;
      e.preventDefault();
      onClose();
    };
    const onPress = (e: Event) => {
      if (!menu.current?.contains(e.target as Node)) onClose();
    };
    window.addEventListener("keydown", onKey, true);
    window.addEventListener("pointerdown", onPress, true);
    return () => {
      window.removeEventListener("keydown", onKey, true);
      window.removeEventListener("pointerdown", onPress, true);
    };
  }, [onClose]);

  const reset = () => {
    onClose();
    void api.resetOverlayPlace().catch(() => undefined);
  };
  return (
    <div ref={menu} className="card-menu" role="menu" aria-label={t("After-call card")} data-hit style={{ left: spot.x, top: spot.y }}>
      <button ref={item} type="button" role="menuitem" className="card-menu-item" onClick={reset}>{t("Reset position")}</button>
    </div>
  );
}
