// When a person can ask for a line to be heard again, and which words they mean. It only says whether the wish can be sent:
// what is heard, and what is clear, the core decides.
import type { Note } from "../CaptionLine";
import type { CallState, LineRecord, TextRange } from "../store/events";
import type { StoredLine } from "../store/lineStore";

/** The relay keeps the last 90 seconds of sound. A line that began longer ago than this is not offered, so that its sound is
 *  still there when the wish arrives, unless the app can hand it over (madad/piece.rs counts with the same number). */
export const STILL_HEARD_MS = 80_000;

/** One of its facts is being listened to at this moment. */
export const isListening = ({ facts }: LineRecord) => facts.some(({ state }) => state === "checking");

/** "Not heard clearly" comes when one points at a word that stayed red. The button stands beside it: pointing would otherwise
 *  take the button away from the line that needs it most. It stands beside "Not checked" too where our user can say that a
 *  value is right (`hasRight`, right.ts): nothing else ever takes that note away. */
export const standsBeside = (note: Note | undefined, hasRight = false) => note?.kind === "notHeard" || (hasRight && note?.kind === "notChecked");

/** "Ask again" also stands beside an open question: the note has the two values, the button the whole sentence to say. */
export const askStandsBeside = (note: Note | undefined) => note?.kind === "ask" || note?.kind === "notChecked" || standsBeside(note);

/** `now_ms`: the time of the call. `note`: what stands under the line now; the button has its place, so with any other note
 *  than those there is none. `older`: this app can hand an older line over once more, so its age does not matter. */
export function canAskAgain({ record, gone }: StoredLine, note: Note | undefined, call: CallState | undefined, now_ms: number, older = false, hasRight = false): boolean {
  if (gone || (note && !standsBeside(note, hasRight)) || record.state === "moving" || isListening(record)) return false;
  if (call?.state !== "live" || call.checks !== "on") return false;
  return older || now_ms - record.start_ms <= STILL_HEARD_MS;
}

/** A name can be added from every finished line while the call goes on: it is for the lines that come, so the age of this one does not
 *  matter, and neither does what stands under it. */
export const canAddName = ({ record, gone }: StoredLine, call: CallState | undefined): boolean =>
  !gone && record.state !== "moving" && (call?.state === "live" || call?.state === "paused");

/** A word with letters and without a digit. What is no name after all, the server says. */
export const isName = (text: string) => /\p{L}/u.test(text) && !/\p{N}/u.test(text);

const WORD = /\S+/gu;
const EDGE = /^[^\p{L}\p{M}\p{N}%$€£]+|[^\p{L}\p{M}\p{N}%$€£]+$/gu;

/** The places of the words in a text, without the signs around them: "(5,000)." is 5,000. */
export function wordsOf(text: string): TextRange[] {
  return [...text.matchAll(WORD)].flatMap(({ 0: word, index }): TextRange[] => {
    const before = word.length - word.replace(/^[^\p{L}\p{M}\p{N}%$€£]+/u, "").length;
    const bare = word.replace(EDGE, "");
    return bare ? [[index + before, index + before + bare.length]] : [];
  });
}
