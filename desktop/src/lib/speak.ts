// Words only a screen reader hears, said through the window's one spoken region (MainApp's, always in the page, so a
// sentence added to it is read; a region drawn with its words already in it often is not).
export const SPEAK_EVENT = "echoledger:speak";

/** Says `words` through the window's spoken region (none in a window without one: nothing is said). */
export function speak(words: string): void {
  window.dispatchEvent(new CustomEvent<string>(SPEAK_EVENT, { detail: words }));
}
