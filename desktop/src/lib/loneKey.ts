/** After a letter, how long the next one is still the same word; and how long a shortcut letter waits for a next one. */
export const SAME_WORD_MS = 1000;
export const ALONE_MS = 500;

/**
 * Tells a one-letter shortcut from a typed word. Who starts to type before a field has the cursor ("Northwind", "Client
 * wants a new site") sends the letters to the window: the first N started the microphone and left the page. A letter is
 * a shortcut only when it stands alone: none just before it, and for one that starts something (`whenAlone`) none just
 * after it either.
 */
export function createLoneKey() {
  let last = Number.NEGATIVE_INFINITY;
  let waits: { key: string; timer: ReturnType<typeof setTimeout> } | null = null;
  const stop = () => {
    if (waits) clearTimeout(waits.timer);
    waits = null;
  };
  return {
    /** Every key of the window comes here first; true: it stands alone so far. `inField`: typed into a field by now. */
    press(key: string, inField: boolean): boolean {
      if (key.length !== 1) return true;
      // The same key again while it waits (an impatient second press) is still that one press.
      if (waits && waits.key === key.toLowerCase()) return false;
      stop();
      const alone = Date.now() - last >= SAME_WORD_MS;
      if (!inField) last = Date.now();
      return alone;
    },
    whenAlone(key: string, act: () => void) {
      stop();
      waits = { key: key.toLowerCase(), timer: setTimeout(() => { waits = null; act(); }, ALONE_MS) };
    },
    stop,
  };
}
