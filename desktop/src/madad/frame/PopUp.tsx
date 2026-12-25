// A small pop-up of the frame, drawn in the page. Esc closes the newest one and never the window, so the key stops here; a press outside
// closes it too, and so does the Tab key when it goes on to the page: nobody is on a button that lies under it. However it goes, the focus goes back to the button it came from when it was inside.
import { useEffect, useLayoutEffect, useRef, type ReactNode, type RefObject } from "react";

/** The open ones, the newest last. */
const opened: object[] = [];

export function PopUp({ id, label, from, onClose, onLeave = onClose, className, children }: { id: string; label: string; from: RefObject<HTMLElement | null>; onClose: () => void; /** The keyboard went on to the page. */ onLeave?: () => void; className: string; children: ReactNode }) {
  const box = useRef<HTMLDivElement>(null);
  const close = useRef(onClose);
  close.current = onClose;
  const leave = useRef(onLeave);
  leave.current = onLeave;
  /** While it is being built React may take it out and put it back once (strict mode): then the field that had the focus gets it again. */
  const had = useRef<Element | null>(null);
  // Before the browser takes it out of the page: afterwards nobody knows where the focus was.
  useLayoutEffect(() => {
    const own = box.current;
    return () => {
      had.current = own?.contains(document.activeElement) ? document.activeElement : null;
      if (had.current) from.current?.querySelector<HTMLElement>("button")?.focus();
    };
  }, [from]);
  useEffect(() => {
    const me = {};
    opened.push(me);
    // A field in it that took the focus keeps it.
    if (!box.current?.contains(document.activeElement)) ((had.current as HTMLElement | null) ?? box.current)?.focus();
    const key = (e: KeyboardEvent) => {
      if (e.key !== "Escape" || opened[opened.length - 1] !== me) return;
      e.preventDefault();
      // Also for the others that listen here: the one below is the newest a moment later.
      e.stopImmediatePropagation();
      close.current();
    };
    const press = (e: PointerEvent) => {
      const at = e.target as Node;
      if (!box.current?.contains(at) && !from.current?.contains(at)) close.current();
    };
    // When the key is let go the keyboard is where it went. A page that it left altogether changes nothing.
    const went = (e: KeyboardEvent) => {
      const at = document.activeElement;
      if (e.key !== "Tab" || opened[opened.length - 1] !== me || !at || at === document.body) return;
      if (!box.current?.contains(at) && !from.current?.contains(at)) leave.current();
    };
    document.addEventListener("keyup", went, true);
    document.addEventListener("keydown", key, true);
    document.addEventListener("pointerdown", press, true);
    return () => {
      opened.splice(opened.indexOf(me), 1);
      document.removeEventListener("keyup", went, true);
      document.removeEventListener("keydown", key, true);
      document.removeEventListener("pointerdown", press, true);
    };
  }, [from]);
  return <div ref={box} id={id} className={`mdf-popup ${className}`} role="dialog" aria-label={label} tabIndex={-1}>{children}</div>;
}
