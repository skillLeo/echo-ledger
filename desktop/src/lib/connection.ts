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

/** Those of them after which the server may have done what was asked: it was reached, and only its answer didn't come. */
const NO_ANSWER: readonly string[] = [
  "The server took too long to answer. Try again in a moment.",
  "The connection to the server was lost. Try again.",
];

/** Whether a text is one of the core's `sentences`, in English or in the window's language. */
export const says = (sentences: readonly string[], text: string) => sentences.some((sentence) => text.trim() === sentence || text.trim() === t(sentence));

/** The sentence for a computer without a network, and the one for a network that reads the traffic (as some hotels' do). */
const [OFFLINE, , , CERTIFICATE] = CONNECTION_WORDS;

/**
 * What kept a request from getting through, by the core's sentence for it: this computer is offline, the server doesn't
 * answer (not reached, too slow, lost on the way), or this network can't be trusted; null for any other text.
 */
export function connectionFault(text: string | null | undefined): "offline" | "server" | "network" | null {
  if (!text || !isConnectionText(text)) return null;
  return says([OFFLINE], text) ? "offline" : says([CERTIFICATE], text) ? "network" : "server";
}

/** Whether a failure's text is the core's connection sentence, in English or in the window's language. */
export const isConnectionText = (text: string): boolean => says(CONNECTION_WORDS, text);

/** Whether the server may have done what was asked all the same: then nothing says that it didn't. */
export const isAnswerLost = (text: string): boolean => says(NO_ANSWER, text);
