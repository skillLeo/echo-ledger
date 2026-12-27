// The wish to hear a line again: a button under it, a press on a word of it, Enter on the keyboard.
export { AgainProvider, AskAgain, type Again } from "./AskAgain";
// `useHearsOlder` is in older.ts alone: it asks the core, and the web page has none.
export { canAskAgain, STILL_HEARD_MS } from "./rule";
