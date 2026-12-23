// A name in a row too short for it (a device's, under the recording pill): cut at the last character that fits, with
// the spaces or the opening bracket a cut leaves at its end taken off before the ellipsis. CSS's own ellipsis keeps
// them ("Headset …", "Headset (…"); this says "Headset…". The whole name stays for screen readers.
import { useEffect, useLayoutEffect, useRef, useState } from "react";

/** What reads badly just before the ellipsis: spaces, an opening bracket, a dash, a comma, a slash or a colon. */
const LOOSE_END = /[\s([{\-–—,/:;]+$/u;

/** The name's first `length` characters, without a loose end, then "…" (pure). */
export function cutName(name: string, length: number): string {
  return `${[...name].slice(0, Math.max(0, length)).join("").replace(LOOSE_END, "")}…`;
}

/**
 * What of `name` fits `element` (drawn with the whole name, as wide as its row lets it be then): the whole name when it
 * fits, else the longest cut ([`cutName`]) that does, measured with a hidden copy of the element so its font and size
 * are the row's.
 */
function fitted(element: HTMLElement, name: string): string {
  if (element.scrollWidth <= element.clientWidth) return name;
  const room = element.getBoundingClientRect().width;
  const probe = element.cloneNode(false) as HTMLElement;
  probe.setAttribute("aria-hidden", "true");
  Object.assign(probe.style, { position: "absolute", visibility: "hidden", inlineSize: "auto", maxInlineSize: "none", minInlineSize: "0", flex: "none", overflow: "visible", whiteSpace: "pre" });
  (element.parentElement ?? element).appendChild(probe);
  const fits = (text: string) => {
    probe.textContent = text;
    return probe.getBoundingClientRect().width <= room + 0.5;
  };
  try {
    // Whole after all (the element's widths are rounded): left as it is.
    if (fits(name)) return name;
    let [low, high] = [0, [...name].length - 1];
    while (low < high) {
      const mid = Math.ceil((low + high) / 2);
      if (fits(cutName(name, mid))) low = mid;
      else high = mid - 1;
    }
    return cutName(name, low);
  } finally {
    probe.remove();
  }
}

/**
 * The name, isolated in its own `<bdi>` (`className` sizes it: it may shrink in its row, with CSS's ellipsis as the
 * fallback), cut to fit once it is drawn and again when the fonts have loaded. Cut, its visible text is hidden from
 * screen readers and the whole name is said instead, in an element of class `hidden` (the look's visually hidden one).
 */
export function CutName({ name, className, hidden }: { name: string; className: string; hidden: string }) {
  const ref = useRef<HTMLElement>(null);
  const [pass, setPass] = useState(0);
  const [cut, setCut] = useState<{ name: string; pass: number; text: string } | null>(null);
  const shown = cut && cut.name === name && cut.pass === pass ? cut.text : name;
  useLayoutEffect(() => {
    const element = ref.current;
    if (!element || shown !== name) return;
    const text = fitted(element, name);
    if (text !== name) setCut({ name, pass, text });
  }, [name, pass, shown]);
  useEffect(() => {
    const fonts = typeof document !== "undefined" ? document.fonts : undefined;
    if (!fonts || fonts.status === "loaded") return;
    let live = true;
    void fonts.ready.then(() => live && setPass((p) => p + 1));
    return () => {
      live = false;
    };
  }, []);
  if (shown === name) return <bdi ref={ref} className={className}>{name}</bdi>;
  return (
    <>
      <bdi ref={ref} className={className} aria-hidden="true">{shown}</bdi>
      <span className={hidden}>{name}</span>
    </>
  );
}
