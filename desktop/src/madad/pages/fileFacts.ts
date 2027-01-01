// What the window shows of the picked file beside the page: who it is and how much there is of it in the head, and in the tab File how many
// calls and documents are read, the last deal and what is still open. It is the answer of the page before a call, so no two places differ.
import { rowLine } from "../../v2/people/rowLine";
import { wordsOf } from "../../v2/people/words";
import { LABELS } from "../../v2/people/data";
import { dayText, isOtherYear } from "../cards";
import type { FileCounts } from "../side/FilePanel";
import type { AgreedItem, CallState } from "../store/events";
import { tileOf, type Tile } from "../strip/DealTiles";
import { word, type WindowLang } from "../words";
import type { BeforeAnswer } from "./beforeAnswer";
import { calledName, COMMA, entriesIn, isUnchecked, type Entry, type OpenEntry } from "./entries";

/** One value of the file. What this call itself says about the same topic stands in its place. */
export interface Fact extends Tile {
  id: string;
  topic?: string;
  about: string;
  /** A program read it, and nobody has looked at it yet. */
  unchecked?: true;
}
export interface FileFacts {
  id: string;
  /** How a sentence names it. */
  name: string;
  /** "Client · 7 calls · 3 documents" */
  about?: string;
  counts: FileCounts;
  facts: readonly Fact[];
  pack: CallState["pack"];
}

export function factsFrom({ file, read, counts, last_agreed: last, open }: BeforeAnswer, lang: WindowLang): FileFacts {
  const name = calledName(file);
  const { valueOf } = entriesIn(lang, name);
  const fact = (entry: Entry, tile: Tile): Fact[] => (tile.value === undefined ? [] : [{ ...tile, value: entry.tax ? valueOf(entry) : tile.value, id: entry.id, topic: entry.topic.id, about: entry.topic.names[lang], ...(isUnchecked(entry) && { unchecked: true, tone: undefined }) }]);
  const deal = (entry: Entry) => (entry.value ? fact(entry, tileOf({ deal: { value: entry.value, proof: entry.proof } }, lang, name)) : []);
  const waits = (entry: OpenEntry): Fact[] => {
    if (entry.what === "promise") {
      const { by, times = 0 } = entry;
      const day = entry.due && dayText(entry.due, lang, { short: true, weekday: false, year: isOtherYear(entry.due) });
      const who = times > 1 ? word("card.times", lang, { count: times }) : !by ? word("before.promised", lang) : by === "me" ? word("before.mePromised", lang) : word("before.theyPromised", lang, { name });
      const value = [who, day && word(entry.late && !isUnchecked(entry) ? "before.late" : "before.due", lang, { day })].filter(Boolean).join(COMMA[lang]);
      return fact(entry, { value: value[0].toUpperCase() + value.slice(1), state: word("W.open", lang), icon: "clock", tone: "care" });
    }
    const isYes = entry.what === "yes_waits";
    if (!entry.value || (!isYes && entry.what !== "offer")) return [];
    // Without a name on it nobody is said to have said it: it is from a document, or it waits, as a yes does.
    const isKnown = entry.by !== undefined || entry.proof[0]?.kind === "document";
    const state: NonNullable<AgreedItem["offer"]>["state"] = isYes || !isKnown ? "yes_me" : "proposed";
    return fact(entry, tileOf({ offer: { value: entry.value, by: entry.by ?? "them", state, proof: entry.proof } }, lang, name));
  };
  const label = LABELS.find((one) => one === file.kind) ?? null;
  return {
    id: file.id,
    name,
    about: counts && rowLine({ label, calls: counts.calls, voiceNotes: counts.voice_notes, documents: counts.documents }, wordsOf(lang)),
    counts: counts ? { calls: counts.calls + counts.voice_notes, documents: counts.documents } : {},
    facts: [...(last && !isUnchecked(last) ? deal(last) : []), ...open.flatMap(waits)],
    pack: read.done < read.of ? { state: "reading", read: read.done, of: read.of } : undefined,
  };
}
