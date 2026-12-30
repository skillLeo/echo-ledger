// The side view gives the strip a fixed share of the window. A whole card over a whole sentence is often higher than that, and then the
// sentence to say was cut in the middle of a line. The card gives way: it is told in two lines that open.
import { useLayoutEffect, useRef, useState, type RefObject } from "react";

/** True while the sentence has no whole place under the whole card `id`. Every other card is tried whole first, and this one again when the
 *  window gets another width or enough height, all before anything is drawn. `place`: where the card stands, whole or in two lines. */
export function useFolds(place: RefObject<HTMLElement | null>, id: string | undefined): boolean {
  const [cut, setCut] = useState<{ id: string; needs: number; width: number }>();
  const folds = id !== undefined && cut?.id === id;
  const look = () => {
    const strip = place.current?.parentElement;
    if (!id || !strip) return;
    // The outer width: a scroll bar that comes and goes with the whole card must not count as another window.
    const { scrollHeight: needs, clientHeight: has, offsetWidth: width } = strip;
    if (!folds) { if (needs > has + 1) setCut({ id, needs, width }); }
    else if (has + 1 >= cut!.needs || width !== cut!.width) setCut(undefined);
  };
  const latest = useRef(look);
  useLayoutEffect(() => { latest.current = look; look(); });
  // Letters that are read later, and a sentence that grows, change the height without a new drawing.
  useLayoutEffect(() => {
    const strip = place.current?.parentElement;
    if (!id || !strip || typeof ResizeObserver === "undefined") return;
    const watch = new ResizeObserver(() => latest.current());
    for (const el of [strip, ...strip.children]) watch.observe(el);
    return () => watch.disconnect();
  }, [id, folds]);
  return folds;
}
