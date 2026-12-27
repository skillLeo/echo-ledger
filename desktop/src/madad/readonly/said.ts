// "Read only, keep nothing" as the core tells it (read_only.rs): what the person chose, and why it did not start or ended by
// itself. The window draws this and reports presses; what may be heard is decided in the core alone.
import { word, type WindowLang, type WordKey } from "../words";

/** What stays of the call that comes: a recording, or nothing but its minutes. */
export type Keep = "recording" | "nothing";

/** read_only.rs `Why`. */
export type ReadOnlyWhy = "recording" | "assistant_on" | "turned_off" | "server_too_old" | "no_connection" | "refused" | "no_captions" | "no_sound";

/** What stands under the choice: it is starting, why it did not (or stopped), or that the call is over. */
export type ReadOnlySays = "opening" | "over" | ReadOnlyWhy;

export function sayIt(says: ReadOnlySays, lang: WindowLang): string {
  const key: WordKey = says === "opening" || says === "over" ? `readOnly.${says}` : `readOnly.why.${says}`;
  return word(key, lang);
}
