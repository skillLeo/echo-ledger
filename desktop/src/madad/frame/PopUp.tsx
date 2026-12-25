// A small pop-up of the frame, drawn in the page. Esc closes it and gives the focus back; Esc never closes the window, so the
// key stops here. A press outside closes it too.
import { useEffect, useRef, type ReactNode, type RefObject } from "react";

export function PopUp({ id, label, from, onClose, className, children }: { id: string; label: string; from: RefObject<HTMLElement | null>; onClose: () => void; className: string; children: ReactNode }) {
  const box = useRef<HTMLDivElement>(null);
  const close = useRef(onClose);
  close.current = onClose;
  useEffect(() => {
    const button = () => from.current?.querySelector<HTMLElement>("button");
    box.current?.focus();
    const key = (e: KeyboardEvent) => {
      if (e.key !== "Escape") return;
      e.preventDefault();
      e.stopPropagation();
      button()?.focus();
      close.current();
    };
    const press = (e: PointerEvent) => {
      const at = e.target as Node;
      if (!box.current?.contains(at) && !from.current?.contains(at)) close.current();
    };
    document.addEventListener("keydown", key, true);
    document.addEventListener("pointerdown", press, true);
    return () => {
      document.removeEventListener("keydown", key, true);
      document.removeEventListener("pointerdown", press, true);
    };
  }, [from]);
  return <div ref={box} id={id} className={`mdf-popup ${className}`} role="dialog" aria-label={label} tabIndex={-1}>{children}</div>;
}
