// "The whole window works": the sign of the mouse that says it (html[data-busy], pointers.css). It is the last choice. First a button that
// works shows its small wheel and its word ("Saving"), or a list shows its loading lines; then the mouse stays as it is. This is for work
// of the whole window that shows nothing else: it comes only after a second, one can still click, and it always goes when the work ends,
// also after an error.

/** How long the window works before the sign comes. */
export const BUSY_AFTER_MS = 1000;
let working = 0;

/** Runs `work` and gives its answer (or its error) on. After a second the mouse says that the window works. */
export async function whileBusy<T>(work: () => Promise<T>, root: HTMLElement = document.documentElement): Promise<T> {
  let counted = false;
  const timer = setTimeout(() => {
    counted = true;
    working += 1;
    root.dataset.busy = "";
  }, BUSY_AFTER_MS);
  try {
    return await work();
  } finally {
    clearTimeout(timer);
    // The last one that ends takes it away.
    if (counted && --working === 0) delete root.dataset.busy;
  }
}
