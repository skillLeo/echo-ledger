/** After a letter, how long the next one is still the same word. */
export const SAME_WORD_MS = 1000;

/**
 * Tells a one-letter shortcut ("?") from a typed word. Who starts to type before a field has the cursor ("What did we agree?") sends the
 * letters to the window: a letter is a shortcut only when none came just before it.
 */
export function createLoneKey() {
  let last = Number.NEGATIVE_INFINITY;
  return {
    /** Every key of the window comes here first; true: it stands alone. `inField`: typed into a field by now. */
    press(key: string, inField: boolean): boolean {
      if (key.length !== 1) return true;
      const alone = Date.now() - last >= SAME_WORD_MS;
      if (!inField) last = Date.now();
      return alone;
    },
  };
}
