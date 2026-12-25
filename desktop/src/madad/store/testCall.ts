// A made-up call for the store's tests, in the contract's messages: two fast speakers without a pause, translations,
// facts that are heard again, corrected, asked and left open, better words, a line taken back, cards, sentences and the
// deal. The same every run; no real speech. It goes when the pretend call (tools/madad-pretend-call) is there.
import type { CallEvent, CallState, CheckCard, Fact, FactState, FinishedLine, LineRecord, Message, Payloads, SnapshotPart, TextRange } from "./events";

export interface CallOptions {
  minutes: number;
  /** Everything that can happen to a line. One line in four has a fact in doubt. */
  facts?: boolean;
  /** Only the finished lines: hours of call, quickly made. */
  linesOnly?: boolean;
}

/** Words a second on each side, and words in a line. */
export const SPEED = 6;
export const LINE_WORDS = 12;
export const CALL = "call-1";

export const callState: CallState = {
  contract: "1.3.0", state: "live", captions: "on", checks: "on", wall: "2026-12-25T11:00:00+03:00", level: "needed",
  sides: { me: { lang: "en" }, them: { lang: "ar" } },
};

type Column = "me" | "them";
const LANG: Record<Column, string> = { me: "en", them: "ar" };
const SAID: Record<Column, string[]> = {
  me: "so the first part is ready and we can start on Monday with the website".split(" "),
  them: "إذن المبلغ لكل شيء الموقع والتطبيق صحيح نبدأ يوم الاثنين بعد الظهر تمام".split(" "),
};
const BOTH: Record<Column, string> = { me: "15% or 50%?", them: "15% أو 50%؟" };
/** The word of a line that carries its fact, and the one the second engine hears better. */
const FACT_AT = 4;
const BETTER_AT = 7;

const wordsOf = (side: Column, n: number) => Array.from({ length: LINE_WORDS }, (_, i) => SAID[side][(n * 7 + i) % SAID[side].length]);
const withWord = (words: string[], at: number, word: string) => words.map((w, i) => (i === at ? word : w));
const placeOf = (words: string[], at: number): TextRange => {
  const from = words.slice(0, at).join(" ").length + (at ? 1 : 0);
  return [from, from + words[at].length];
};

export function fastCall({ minutes, facts = false, linesOnly = false }: CallOptions): CallEvent[] {
  type Timed = { [T in keyof Payloads]: { at_ms: number; type: T; data: Payloads[T] } }[keyof Payloads];
  const made: Timed[] = [];
  const at = <T extends keyof Payloads>(ms: number, type: T, data: Payloads[T]) => void made.push({ at_ms: Math.round(ms), type, data } as Timed);
  const step = 1000 / SPEED;
  const lineMs = LINE_WORDS * step;

  at(0, "call.state", callState);
  for (const side of ["me", "them"] as const) {
    const other = side === "me" ? "them" : "me";
    // The other side starts half a line later, so two lines never start in the same paint.
    for (let n = 1, start = side === "me" ? 0 : (lineMs + step) / 2; start + lineMs <= minutes * 60_000; n++, start += lineMs) {
      const id = `${side}-${n}`;
      const end = start + (LINE_WORDS - 0.5) * step;
      const inDoubt = facts && n % 4 === 1;
      const isWord = n % 16 === 13;
      const better = facts && n % 10 === 4;
      const wordsIn = (column: Column) => (inDoubt && !isWord ? withWord(wordsOf(column, n), FACT_AT, "15%") : wordsOf(column, n));
      const said = wordsIn(side);
      const meant = wordsIn(other);
      const heard = (better ? withWord(said, BETTER_AT, side === "me" ? "bank" : "بنك") : said).join(" ");

      let rev = 0;
      const head = { id, side, n, start_ms: Math.round(start), lang: LANG[side], ears: 1 };
      if (!linesOnly) {
        for (let i = 0; i < LINE_WORDS; i++) {
          const text = said.slice(0, i + 1).join(" ");
          // The last two words may still change; the translation is four words behind.
          const stable = said.slice(0, Math.max(0, i - 1)).join(" ").length;
          const translation = { lang: LANG[other], text: meant.slice(0, Math.max(0, i - 3)).join(" "), state: "moving", stable: 0 } as const;
          at(start + i * step, "line.words", { line: { ...head, rev: ++rev, state: "moving", shown: { text, from: "ear1", stable }, translation, facts: [] } });
        }
      }

      const fact: Fact = {
        id: `${id}/f1`, ...(isWord ? { kind: "word", value: said[FACT_AT] } : { kind: "percent", value: 15 }), state: "held", ears: 1, tries: 0,
        in_heard: placeOf(said, FACT_AT), in_shown: placeOf(said, FACT_AT), in_translation: placeOf(meant, FACT_AT),
        sound: [Math.round(start + FACT_AT * step), Math.round(start + (FACT_AT + 1) * step)], readings: [{ value: isWord ? said[FACT_AT] : 15, text: said[FACT_AT], ears: 1 }],
      };
      let line: FinishedLine = {
        ...head, rev: ++rev, state: linesOnly && !inDoubt ? "clear" : "held", end_ms: Math.round(end), heard: { text: heard }, shown: { text: heard, from: "ear1" },
        translation: { lang: LANG[other], text: meant.join(" "), state: linesOnly ? "settled" : "moving", ...(linesOnly ? {} : { stable: 0 }) }, facts: inDoubt ? [fact] : [],
      };
      at(end, "line.final", { line });
      if (linesOnly) continue;
      if (facts && side === "me" && n % 20 === 7) {
        at(end + 300, "line.gone", { line_id: id, reason: "echo" });
        continue;
      }
      const next = (change: Partial<FinishedLine>) => (line = { ...line, ...change, rev: ++rev });
      /** The fact in another state, and its words in both texts when they change. */
      const doubt = (state: FactState, change: Partial<Extract<Fact, { kind: "percent" }>> = {}, words?: { said: string; meant: string }) => {
        const now = words ? withWord(said, FACT_AT, words.said) : said;
        const then = words ? withWord(meant, FACT_AT, words.meant) : meant;
        const facts = [{ ...line.facts[0], state, in_shown: placeOf(now, FACT_AT), in_translation: placeOf(then, FACT_AT), ...change } as Fact];
        return next({ state, facts, shown: { ...line.shown, text: now.join(" ") }, translation: { ...line.translation!, text: then.join(" ") } });
      };

      const state = inDoubt ? "checking" : "clear";
      const shown = { text: said.join(" "), from: better ? "ear2" : "ear1" } as const;
      at(end + 400, "line.settled", { line: next({ ears: 2, state, shown, facts: line.facts.map((f) => ({ ...f, state })) }), changed: better });
      const fact_id = fact.id;
      if (inDoubt) at(end + 400, "fact.checking", { line: doubt("checking", { tries: 1 }), fact_id, by: "ears" });
      at(end + 800, "line.translation", { line: next({ translation: { lang: LANG[other], text: meant.join(" "), state: "settled" } }) });
      if (!inDoubt) continue;

      const why = { line_id: id, fact_id };
      const since_ms = Math.round(end + 1700);
      const percent = (value: number) => ({ kind: "percent", value }) as const;
      if (n % 16 === 1) {
        at(end + 1500, "fact.clear", { line: doubt("clear", { tries: 2, ears: 2 }), fact_id, changed: false, by: "listen_again" });
      } else if (n % 16 === 5) {
        const clear = doubt("clear", { value: 50, tries: 2, ears: 2 }, { said: "50%", meant: "50%" });
        at(end + 1500, "fact.clear", { line: { ...clear, shown: { ...clear.shown, corrected: true } }, fact_id, changed: true, by: "listen_again" });
        at(end + 1700, "check.card", { card: { id: `card-${id}`, check: 2, level: "amber", title_key: "check.changed_in_call", vars: { before: percent(15), now: percent(50) }, proof: [], why, since_ms } });
        at(end + 2500, "say.text", { id: `say-${id}`, purpose: "reply", lang: LANG.them, text: "خمسون بالمئة؟", meaning: { lang: "en", text: "Fifty percent?" }, card_id: `card-${id}`, why });
        at(end + 6000, "check.gone", { card_id: `card-${id}`, reason: "expired" });
        at(end + 7000, "say.gone", { id: `say-${id}`, reason: "expired" });
      } else if (n % 16 === 9) {
        const question = { lang: "ar", text: "خمسة عشر أو خمسون؟", meaning: { lang: "en", text: "Fifteen or fifty?" } };
        at(end + 4000, "fact.ask", { line: doubt("ask", { tries: 3, question }, { said: BOTH[side], meant: BOTH[other] }), fact_id });
        at(end + 4100, "check.card", { card: { id: `card-${id}`, check: 7, level: "red", title_key: "check.not_sure", why, since_ms } });
        at(end + 8900, "check.gone", { card_id: `card-${id}`, reason: "answered" });
        at(end + 9000, "fact.clear", { line: doubt("clear", { question: undefined }), fact_id, changed: false, by: "tap" });
        const proof = { kind: "this_call", line_id: id, fact_id, start_ms: line.start_ms, end_ms: line.end_ms, said_by: side, quote: line.shown.text, quote_lang: LANG[side] } as const;
        at(end + 9100, "agreed.changed", { state: "draft", items: [{ id: "ag-1", version: 1, topic: { id: "t-1", names: { en: "First payment", ar: "الدفعة الأولى", ur: "پہلی قسط" } }, deal: { value: percent(15), proof: [proof] } }] });
      } else {
        at(end + 4000, "fact.unsure", { line: doubt("unsure", { tries: 3 }), fact_id });
      }
    }
  }
  at(minutes * 60_000 + 10_000, "call.state", { ...callState, state: "after" });
  // In the order of time, numbered from 1; messages of the same moment keep the order they were made in.
  return made.sort((a, b) => a.at_ms - b.at_ms).map((message, i) => ({ v: 1, seq: i + 1, call: CALL, ...message }) as CallEvent);
}

/** The whole call for a late reader, as the recording app gives it: parts of at most 64 KiB, the newest line first. */
export function snapshotParts(lines: readonly LineRecord[], around: Pick<SnapshotPart, "call" | "agreed" | "card" | "say">, { seq, at_ms }: { seq: number; at_ms: number }, partBytes = 65_536): Message<"call.snapshot">[] {
  const bytes = (value: unknown) => new TextEncoder().encode(JSON.stringify(value)).length;
  const part = (data: SnapshotPart): Message<"call.snapshot"> => ({ v: 1, seq, type: "call.snapshot", call: CALL, at_ms, data });
  // The lines that the card, the sentence and the deal point to come with part 1, wherever they stand.
  const proofs = around.agreed?.items.flatMap((item) => [...(item.deal?.proof ?? []), ...(item.offer?.proof ?? [])]) ?? [];
  const needed = new Set([around.card?.why?.line_id, around.say?.why.line_id, ...proofs.map((proof) => ("line_id" in proof ? proof.line_id : undefined))]);
  const newestFirst = [...lines].reverse();
  const order = [...newestFirst.filter((line) => needed.has(line.id)), ...newestFirst.filter((line) => !needed.has(line.id))];

  const parts = [part({ part: 1, ...around, lines: [] })];
  let size = bytes(parts[0]) + 30; // room for `last` and `older`
  for (const line of order) {
    const more = bytes(line) + 1;
    if (size + more > partBytes) {
      parts.push(part({ part: parts.length + 1, lines: [] }));
      size = bytes(parts[parts.length - 1]) + 30 + 4;
    }
    parts[parts.length - 1].data.lines.push(line);
    size += more;
  }
  Object.assign(parts[parts.length - 1].data, { last: true, older: 0 });
  return parts;
}

/** A card of one colour about a line, or about a fact in it. */
export const cardOf = (id: string, level: CheckCard["level"], line_id: string, fact_id?: string): CheckCard => {
  const rest = { id, why: { line_id, ...(fact_id ? { fact_id } : {}) }, since_ms: 0 };
  const now = { kind: "amount", value: 4000 } as const;
  if (level === "red") return { ...rest, check: 7, level, title_key: "check.not_sure" };
  if (level === "teal") return { ...rest, check: 8, level, title_key: "check.other_words", vars: { said: "SOW" } };
  if (level === "green") return { ...rest, check: 9, level, title_key: "check.both_yes", vars: { item_ids: ["ag-1"] } };
  return { ...rest, check: 1, level, title_key: "check.price_changed", vars: { agreed: { kind: "amount", value: 5000 }, now } };
};
