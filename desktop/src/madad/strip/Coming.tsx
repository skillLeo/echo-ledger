// A card in its place: as it comes, and small enough for it. The call window's strip and the web page show their cards in this.
import { useEffect, useLayoutEffect, useRef, type ReactNode } from "react";
import { faces } from "../styles";

/** Its place keeps its height, so many words get smaller letters; only what does not fit even then can be scrolled. Nothing is cut off. */
const FITS = ["", "small", "scroll"] as const;
export function fit(box: HTMLElement) {
  const card = box.querySelector<HTMLElement>(".mdc");
  for (const step of FITS) {
    box.dataset.fit = step;
    if (![...box.querySelectorAll(".mdc, .mdc-main, .mdc-pair, .mdc-points")].some((el) => el.scrollHeight > el.clientHeight + 1)) break;
  }
  // Without a button inside (the web page has none) the keyboard could not scroll it.
  if (box.dataset.fit === "scroll" && card && !card.querySelector("button, a")) card.tabIndex = 0;
  else card?.removeAttribute("tabindex");
}

/** A card or a sentence as it comes. When it goes while the keyboard is on one of its buttons, the keyboard stays at its place. */
export function Coming({ children }: { children: ReactNode }) {
  const box = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => { fit(box.current!); });
  useEffect(() => {
    const own = box.current!;
    let here = true;
    // A font that is read for the first time comes after the first drawing, and is higher or wider than the one in its place. WebKit can call
    // its fonts "ready" before the last of them is there, so the page's own are waited for one by one.
    void Promise.all([document.fonts?.ready, ...faces]).then(() => { if (here) fit(own); });
    const watch = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(() => fit(own));
    watch?.observe(own);
    return () => { here = false; watch?.disconnect(); };
  }, []);
  useLayoutEffect(() => {
    const own = box.current!;
    const place = own.parentElement;
    return () => { if (own.contains(document.activeElement)) place?.focus(); };
  }, []);
  return <div ref={box} className="mds-in">{children}</div>;
}
