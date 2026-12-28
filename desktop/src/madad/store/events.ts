// What comes to the call window while a call runs, and the commands it sends back, with the names and shapes of
// docs/MADAD_CONTRACT.md 1.3.0. Every type of the contract is in this one file, so a new version of the contract changes
// only this file and the store beside it. contractExamples.ts holds the contract's own examples against these types.
// Times are whole milliseconds on the recording's own clock. A place in a text counts UTF-16 units, as JavaScript does.

/** `both`: one microphone hears everybody. */
export type Side = "me" | "them" | "both";
type OneSide = Exclude<Side, "both">;

/** [from, to) in the exact text it belongs to. Never empty, always whole words. */
export type TextRange = readonly [from: number, to: number];

export interface Words {
  lang: string;
  text: string;
}
export interface Names {
  en: string;
  ar: string;
  ur: string;
}
export interface Topic {
  id: string;
  names: Names;
}

// Section 4: the line.

type Per = "hour" | "day" | "week" | "month" | "year" | "piece";

/** What was said, by kind, never a guess. */
export type Value =
  /** The unit is the ISO 4217 code when the country was said (SAR), else riyal, dirham, dinar, dollar, rupee or pound. */
  | { kind: "amount"; value: number; unit?: string; per?: Per }
  | { kind: "number"; value: number; unit?: string }
  | { kind: "percent"; value: number }
  | { kind: "duration"; value: number; unit?: "minute" | "hour" | "day" | "week" | "month" | "year" | "installment" }
  /** Minutes after 12 o'clock, 0 to 719. */
  | { kind: "time"; value: { min: number; half?: "am" | "pm" } }
  | { kind: "date"; value: { day: number; month?: number | "ramadan"; year?: number } }
  | { kind: "weekday"; value: "monday" | "tuesday" | "wednesday" | "thursday" | "friday" | "saturday" | "sunday" }
  | { kind: "day"; value: "today" | "tomorrow" | "yesterday" | "day after tomorrow" | "kal" | "parson" | "next week" | "next month" }
  | { kind: "month"; value: number }
  | { kind: "per"; value: Per }
  | { kind: "prayer"; value: "fajr" | "dhuhr" | "asr" | "maghrib" | "isha"; unit?: "after" | "before" }
  /** `q1` to `q4`: a quarter of the year. */
  | { kind: "event"; value: "ramadan" | "eid" | "national day" | "q1" | "q2" | "q3" | "q4"; unit?: "after" | "before" }
  | { kind: "code"; value: string }
  | { kind: "not"; value: "not" }
  | { kind: "name"; value: string }
  | { kind: "yesno"; value: "yes" | "no" | "not yet" }
  /** An ordinary word that was not heard well. */
  | { kind: "word"; value: string };

/** `null`: listening again found that it was never said. Then nothing is painted or used for the fact. Without a value:
    heard, but no engine could read it yet. Such a fact is never clear. */
type AsHeard<V extends Value> = V extends Value ? Omit<V, "value"> & { value?: V["value"] | null } : never;

export type FactState = "held" | "clear" | "checking" | "ask" | "unsure" | "not_checked";

interface FactPlace {
  /** "them-142/f1" */
  id: string;
  in_shown: TextRange;
  in_translation?: TextRange;
}

/** All that a moving line says of a fact. */
export interface MovingFact extends FactPlace {
  kind: Value["kind"];
  state: "held";
}

/** A piece of a line that can hurt when it is wrong. */
export type Fact = AsHeard<Value> &
  FactPlace & {
    state: FactState;
    in_heard: TextRange;
    /** The texts in which the value itself does not stand: the place there covers the words it changes. */
    missing?: ("heard" | "shown" | "translation")[];
    /** "4 to 5 thousand" is one range, not two prices. */
    range?: { with: string; end: "low" | "high" };
    /** Said as "about". */
    soft?: boolean;
    two_meanings?: string[];
    also?: Value[];
    ref?: string;
    /** From and to, in the recording. */
    sound: readonly [start_ms: number, end_ms: number];
    /** Different engines that heard this value. */
    ears: number;
    /** Every value that was heard. `null`: this ear did not hear it. Without a value: it cannot be read as a number.
        `kind` only when it is another one than the fact's: "50 percent" beside "15 riyals". */
    readings: { kind?: Value["kind"]; value?: Value["value"] | null; unit?: string; text: string; ears: number }[];
    tries: number;
    /** Only in `ask`: what our user can ask, and the same in their own language. */
    question?: Words & { meaning?: Words };
  };

/** The words on the screen. */
export interface Shown {
  text: string;
  from: "ear1" | "ear2";
  names?: boolean;
  /** Listening again changed a fact in it. */
  corrected?: boolean;
  /** Only while the line moves: this much from the start will not change any more. */
  stable?: number;
}

export interface Translation extends Words {
  state: "moving" | "settled";
  stable?: number;
  /** Places where it still says something else than the line. Without a fact, nobody said it at all. */
  doubt?: { at: TextRange; fact_id?: string }[];
  /** What stood here before another model said a number, a date, a name or a "not" otherwise. Our user may have said it already. */
  was?: string;
}

interface AnyLine {
  /** "<side>-<n>", never used again in this call. */
  id: string;
  side: Side;
  n: number;
  /** One more with every message about the line. */
  rev: number;
  start_ms: number;
  lang?: string;
  /** Only without `lang`: what its side spoke when the line began. */
  side_lang?: string;
  dialect?: string;
  speaker?: string;
  ears: number;
  shown: Shown;
  /** From the first message on when there will be one, with an empty text until its words come. */
  translation?: Translation;
  meta?: unknown;
}

export interface MovingLine extends AnyLine {
  state: "moving";
  facts: MovingFact[];
}

/** From line.final on. Its state is the worst one of its facts. */
export interface FinishedLine extends AnyLine {
  state: FactState;
  end_ms: number;
  echo?: boolean;
  /** Ear 1 never finished it, so nobody heard how its sentence goes on: not sure, and never a yes, a price or an agreement. */
  cut?: true;
  sound?: "normal" | "quiet" | "clipped" | "gaps";
  ear2?: { ms: number; agrees: boolean; text?: string };
  heard: { text: string; conf?: number };
  facts: Fact[];
}

/** The one shape of a spoken line. Every message about it carries all of it. */
export type LineRecord = MovingLine | FinishedLine;

// Section 6: the call around its lines.

/** The line, and the fact in it, that a card or a sentence stands on. */
export interface Why {
  line_id: string;
  fact_id?: string;
}

interface Quote {
  quote: string;
  quote_lang: string;
}
interface Spoken extends Quote {
  start_ms: number;
  end_ms: number;
  said_by: Side;
}
export type Proof =
  | ({ kind: "this_call"; line_id: string; fact_id?: string } & Spoken)
  | ({ kind: "call" | "voice_note"; recording_id: string; at: string; playable: boolean } & Spoken)
  | ({ kind: "document"; file_id: string; name: string; page?: number; at?: string } & Quote)
  | { kind: "rule"; rule_id: string; text: string }
  | { kind: "calendar"; country: string; date: string; names?: Names; source: string }
  | { kind: "web"; url: string; title: string; place?: string; quote: string; checked_at: string }
  /** `said_by`: whose yes our user tells us about. Then `text` is no quote, and nobody shows it as words of the other side. */
  | { kind: "user"; text: string; at: string; said_by?: OneSide };

/** A value in a card or in the deal: as in a fact, or words such as "Separate price". */
export type CardValue = Value | { kind: "text"; names: Names };
interface TimeThere {
  city: string;
  date?: string;
  time: string;
}

/** One card, by check. Its texts are keys and `vars`, never ready sentences. */
export type CheckCard = {
  id: string;
  topic?: Topic;
  /** At least one entry for checks 1 to 6 and 9. */
  proof?: Proof[];
  why: Why;
  since_ms: number;
  /** Never in a shared window, on a client's page or in an export. */
  private?: boolean;
  /** This kind of check is not good enough for customers yet: only the people of our trial have it, and the card says "test". */
  trial?: boolean;
  file_id?: string;
} & (
  | { check: 1; level: "amber"; title_key: "check.price_changed" | "check.deal_changed"; vars: { agreed: CardValue; now: CardValue; agreed_for?: Topic[]; now_for?: Topic[]; difference?: CardValue } }
  | { check: 2; level: "amber"; title_key: "check.changed_in_call"; vars: { before: CardValue; now: CardValue } }
  | { check: 3; level: "amber"; title_key: "check.extra_work"; vars: { part: Topic; own_price?: CardValue } }
  | { check: 4; level: "amber"; title_key: "check.day_off"; vars: { date: string; country: string; reason: "weekend" | "holiday"; holiday?: Names; expected?: boolean; better?: string; days?: { date: string; off: boolean }[] } }
  | { check: 5; level: "amber"; title_key: "check.promise"; vars: { by: OneSide; what: Names; due: string; new_due?: string; times?: number } }
  | { check: 6; level: "amber"; title_key: "check.your_rule"; vars: { op: "at_least" | "at_most" | "never"; limit?: CardValue; now: CardValue; agreed?: CardValue; agreed_for?: Topic[]; now_for?: Topic[]; difference?: CardValue; before?: CardValue } }
  | { check: 7; level: "red"; title_key: "check.not_sure"; vars?: Record<string, never> }
  | { check: 8; level: "teal"; title_key: "check.other_words"; vars: { said: string; clock?: Record<OneSide, TimeThere>; number?: number } }
  | { check: 9; level: "green"; title_key: "check.both_yes"; vars: { item_ids: string[] } }
);

/** A private card on a web page: all else was taken out on the way. */
export type HiddenCard = Pick<CheckCard, "id" | "check" | "level" | "title_key" | "trial"> & { private: true; vars?: undefined; proof?: undefined; why?: undefined };

/** A sentence to say, whole and already checked, or a short note only for our user: at least one of the two. "What did I
 *  miss?" has points instead, the oldest first: who spoke and when stands in each one's line. */
export type Say = {
  id: string;
  card_id?: string;
  why: Why;
  sources?: Proof[];
  file_id?: string;
} & (
  | ({ purpose: "reply" | "read_back" | "answer"; points?: undefined } & ((Words & { meaning: Words; note?: Words }) | { text?: undefined; note: Words }))
  | { purpose: "missed"; lang: string; points: { line_id: string; text: string }[]; text?: undefined; note?: undefined }
);

export interface AgreedItem {
  id: string;
  version: number;
  topic: Topic;
  /** What both sides said yes to. */
  deal?: { value: CardValue; proof: Proof[] };
  /** What one side says now. */
  offer?: { value: CardValue; by: OneSide; state: "proposed" | "read_back" | "yes_me" | "yes_them"; proof: Proof[] };
}

/** The deal of this call, always with all its items. */
export interface Agreed {
  state: "none" | "draft" | "reading_back" | "waiting_them" | "waiting_me" | "agreed";
  agreed_at?: string;
  items: AgreedItem[];
  file_id?: string;
}

export type Level = "captions" | "needed" | "every_line";

export interface CallState {
  contract: string;
  state: "before" | "live" | "paused" | "after" | "ended";
  captions: "on" | "reconnecting" | "off";
  checks: "on" | "paused" | "off";
  /** Beside `paused`: this call has had as many as it may, or there are none for its language yet, until they are on again. */
  checks_why?: "used_up" | "language" | "language_unknown";
  /** `off`: nobody can write a sentence in this call. Missing means on. */
  sentences?: "on" | "off";
  /** Beside `off`: this call has had as many as it may, until it ends. */
  sentences_why?: "used_up";
  /** `off`: not every problem would be found, because no model looks at the lines or a check is off for this person. The second ear goes on. Missing means on. */
  looks?: "on" | "off";
  /** When the first translator had no money any more in this call: a simpler one goes on alone. Missing: it has not come, or the first one is there again. */
  translator_used_up_ms?: number;
  /** The time of day at this message. */
  wall: string;
  level: Level;
  /** `city`: an id of services/madad-days/data/cities.json. */
  sides: Record<OneSide, { lang: string; name?: string; tz?: string; country?: string; city?: string }>;
  file_id?: string;
  /** How much of the person's file the checks have, never more than the relay says. */
  pack?: { state: "none" | "reading" | "ready"; read?: number; of?: number };
  recording_id?: string;
  app?: string;
  device?: string;
  /** Where the computer lost the sound of a side although somebody spoke there, the oldest first. */
  missing?: MissingSound[];
  message_key?: string;
  vars?: Record<string, unknown>;
}

export interface MissingSound {
  side: Side;
  start_ms: number;
  end_ms: number;
  /** For a part of it nobody can say whether anything is missing: it is as long as it can be. */
  maybe?: boolean;
}

type GoneReason = "replaced" | "closed" | "not_important" | "wrong" | "answered" | "expired" | "fact_changed" | "line_gone" | "file_changed" | "call_ended";

/** One part of the whole call for a late reader (section 8), newest lines first. */
export interface SnapshotPart {
  /** From 1. */
  part: number;
  last?: boolean;
  /** In the last part: older lines that were left out. */
  older?: number;
  /** The call around the lines comes with part 1. */
  call?: CallState;
  agreed?: Agreed;
  card?: CheckCard | HiddenCard;
  say?: Say;
  lines: LineRecord[];
}

// Sections 3, 6 and 7: the messages and the commands.

interface AboutFact {
  line: FinishedLine;
  fact_id: string;
}

/** What each type of message carries. */
export interface Payloads {
  "call.state": CallState;
  "line.words": { line: MovingLine };
  "line.final": { line: FinishedLine };
  /** Once for every finished line. `changed`: these are not the words of line.final. */
  "line.settled": { line: FinishedLine; changed: boolean };
  "line.translation": { line: FinishedLine };
  "line.gone": { line_id: string; reason: "echo" | "empty" };
  "fact.checking": AboutFact & { by: "ears" | "user" };
  "fact.clear": AboutFact & { changed: boolean; by: "ear2" | "listen_again" | "answer" | "tap" };
  "fact.ask": AboutFact;
  "fact.unsure": AboutFact;
  "fact.not_checked": AboutFact;
  "check.card": { card: CheckCard | HiddenCard };
  "check.gone": { card_id: string; reason: GoneReason };
  "say.text": Say;
  "say.gone": { id: string; reason: GoneReason };
  "agreed.changed": Agreed;
  "call.snapshot": SnapshotPart;
}

/** One message. `seq` starts at 1 in each call and grows by one: a missing number is a lost message. */
export interface Message<T extends keyof Payloads> {
  v: 1;
  seq: number;
  type: T;
  call: string;
  at_ms: number;
  data: Payloads[T];
}
export type CallEvent = { [T in keyof Payloads]: Message<T> }[keyof Payloads];

type Nothing = Record<string, never>;

/** What each command of the user carries. */
export interface CommandData {
  /** `reading`: its place in the fact's readings, from 0. */
  "fact.pick": { line_id: string; fact_id: string; reading: number };
  /** `at`: a place in `shown.text`. */
  "line.listen_again": { line_id: string; at?: TextRange };
  "card.not_important": { card_id: string };
  "card.wrong": { card_id: string };
  "card.close": { card_id: string };
  /** Another day of the week on a card about a day off. */
  "card.day": { card_id: string; date: string };
  "say.another": { id: string };
  "say.close": { id: string };
  "say.ask": { text: string };
  /** "What did I miss?" When no sentence comes within 5 seconds there was nothing. */
  "say.missed": Nothing;
  "level.set": { level: Level };
  "file.pick": { file_id: string | null };
  "agreed.read_back": Nothing;
  "agreed.i_said_it": Nothing;
  /** Only while the checks are paused or off, and only while their yes is waited for. */
  "agreed.they_said_yes": Nothing;
  "agreed.stop": Nothing;
  "agreed.send_card": Nothing;
  "agreed.remove": { item_id: string };
}

/** One command to the recording app. The same `command_id` twice counts once. */
export type Command = { [C in keyof CommandData]: { v: 1; command: C; command_id: string; call: string; data: CommandData[C] } }[keyof CommandData];
