// A label's icon by its name in the shared icon list (contract 2.0.0-ce, "Icons and colours"). The drawings come with
// the app's copy of that list (one data file from a pinned Tabler release); until a name is in it, the app draws the
// label's dot instead, as the contract says an app that does not know an icon does.
import type { IconType } from "../components/Button";

/** The icons this app can draw, by the shared list's names. */
const KNOWN: ReadonlyMap<string, IconType> = new Map();

/** The drawing for a label's icon name, or null for its dot (no icon, or one this app doesn't know). */
export function labelIcon(name: string | null | undefined): IconType | null {
  return (name && KNOWN.get(name)) || null;
}
