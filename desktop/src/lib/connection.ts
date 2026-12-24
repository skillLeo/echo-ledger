// A request that didn't reach the server, as the core tells it (src-tauri/src/error.rs `Connection`, DP-B8): one calm
// sentence by what went wrong, in the window's language (the core says it through its words, words.rs), never the
// transport's own text, which goes to the log only. The window tells such a failure by these sentences.
import { t } from "../i18n/locale";

/** Each sentence the core gives for a failed connection, in its English (error.rs `Connection::sentence`). */
export const CONNECTION_WORDS: readonly string[] = [
  "You're offline. Check your internet connection and try again.",
  "EchoLedger couldn't reach the server. Try again in a moment.",
  "The server took too long to answer. Try again in a moment.",
  "The server's security certificate wasn't accepted, so EchoLedger didn't connect. Try again on another network.",
  "The connection to the server was lost. Try again.",
];

/** Whether a failure's text is the core's connection sentence, in English or in the window's language. */
export function isConnectionText(text: string): boolean {
  const said = text.trim();
  return CONNECTION_WORDS.some((sentence) => said === sentence || said === t(sentence));
}
