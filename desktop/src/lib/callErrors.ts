// When something breaks in the call window or its small bar, the console gets one fixed sentence. An error's own text can
// hold words of the call (a card that could not be drawn, a value that was no number), and React, the browser and the
// window's boundary would each print it. Error reports stay as they are: they send a name and places, never a text.
import type { RootOptions } from "react-dom/client";

export const STOPPED_DRAWING = "The call window stopped drawing.";
export const DID_NOT_WORK = "Something in the call window did not work.";

/** The windows that show words of a call and print none of them: the call window and the small bar. */
export const printsNoErrorText = (label: string) => label === "call" || label === "call-bar";

const says = () => console.error(STOPPED_DRAWING);

/** For React's root: every error it caught, did not catch or got over. Nothing for the other windows. */
export function quietRoot(label: string): RootOptions | undefined {
  return printsNoErrorText(label) ? { onCaughtError: says, onUncaughtError: says, onRecoverableError: says } : undefined;
}

/** What breaks outside drawing (a button's work, an answer from the core): the browser prints it unless it is told not to. */
export function quietWindow(label: string, target: Window = window): void {
  if (!printsNoErrorText(label)) return;
  for (const kind of ["error", "unhandledrejection"]) {
    target.addEventListener(kind, (event) => {
      event.preventDefault();
      console.error(DID_NOT_WORK);
    });
  }
}
