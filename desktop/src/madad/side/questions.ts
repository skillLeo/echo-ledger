// The questions our user asked in this call and what came back. An answer names the command it is for, so a late one still stands under
// its own question, and one that nobody asked for never stands under ours: there it would say something else.
import { useEffect, useState } from "react";
import type { Payloads, Say } from "../store/events";

/** When no answer came for so long, nothing was found. A later one still takes its place. */
export const ANSWER_MS = 20_000;

export interface Question {
  /** Of one that was asked: the `command_id` it went off with. */
  id: string;
  /** Missing: the answer came by itself, to a question of the other side. */
  text?: string;
  /** When it went off. */
  at?: number;
  state: "looking" | "unsure" | "answered" | "used_up" | "resting";
  say?: Say;
}

/** Why a sentence was taken away because it is not right any more. For every other reason it only made room. */
const NOT_TRUE: ReadonlySet<string> = new Set(["wrong", "fact_changed", "line_gone", "file_changed"] satisfies Payloads["say.gone"]["reason"][]);

/** The contract has the command on the sentence since 1.4.0. */
export type Answered = Say & { command_id?: string };

export function withAnswer(list: readonly Question[], say: Answered): readonly Question[] {
  if (say.purpose !== "answer" || list.some((one) => one.say?.id === say.id)) return list;
  if (say.command_id !== undefined && list.some((one) => one.id === say.command_id)) return list.map((one) => (one.id === say.command_id ? { ...one, state: "answered", say } : one));
  return [...list, { id: say.id, state: "answered", say }];
}

/** An answer that is not true any more leaves; the question stays, without one. */
export const without = (list: readonly Question[], id: string): readonly Question[] =>
  list.flatMap((one) => (one.say?.id !== id ? one : one.text === undefined ? [] : { ...one, state: "unsure" as const, say: undefined }));

/** The whole call came anew. What was taken back in between was never told, so of the answers only the one that stands now is still true. */
export const afterWhole = (list: readonly Question[], say: Say | undefined): readonly Question[] => list.filter((one) => !one.say || one.say.id === say?.id);

export interface QuestionsOf {
  /** What stands for this call: with the next one its questions are gone. */
  of?: unknown;
  /** The number of the last snapshot (contract, section 8). */
  whole?: number;
  /** The sentence that stands in the strip. */
  say: Answered | undefined;
  /** The last sentence that was taken away, and why. */
  gone?: Payloads["say.gone"];
  /** Answers about one person or project are never shown beside another. */
  file_id: string | undefined;
  /** Sends the question and gives the `command_id` it went off with. */
  onAsk: ((text: string) => string) | null;
  /** The suggested answers of this call are used up: what still waits says so at once. */
  used?: boolean;
  /** No model answers for now. What is known is still answered; a question that gets nothing says that, and not that nothing was found. */
  rests?: boolean;
}

export function useQuestions({ of, whole, say, gone, file_id, onAsk, used, rests }: QuestionsOf) {
  const [now, setNow] = useState<{ of?: unknown; whole?: number; file_id?: string; list: readonly Question[] }>({ of, whole, file_id, list: [] });
  const mine = (one: typeof now) => (one.of !== of || one.file_id !== file_id ? [] : one.whole === whole ? one.list : afterWhole(one.list, say));
  const list = mine(now);
  const change = (next: (list: readonly Question[]) => readonly Question[]) => setNow((old) => ({ of, whole, file_id, list: next(mine(old)) }));
  const first = list.find((one) => one.state === "looking");
  const looking = first?.id;
  useEffect(() => { if (whole !== undefined) change((old) => old); }, [whole]);
  useEffect(() => { if (say && (say.file_id === undefined || say.file_id === file_id)) change((old) => withAnswer(old, say)); }, [of, whole, say, file_id]);
  useEffect(() => { if (gone && NOT_TRUE.has(gone.reason)) change((old) => without(old, gone.id)); }, [gone]);
  // One that was on its way to an answer already still gets it: it takes this place as a late one does.
  useEffect(() => { if (used && looking) change((old) => old.map((one) => (one.state === "looking" ? { ...one, state: "used_up" } : one))); }, [used, looking]);
  useEffect(() => {
    if (!first) return;
    const end = setTimeout(() => change((old) => old.map((one) => (one.id === looking ? { ...one, state: rests ? "resting" : "unsure" } : one))), Math.min(ANSWER_MS, Math.max(0, (first.at ?? 0) + ANSWER_MS - Date.now())));
    return () => clearTimeout(end);
  }, [looking, whole, rests]);
  const add = onAsk && ((text: string) => {
    const id = onAsk(text);
    change((old) => [...old, { id, text, at: Date.now(), state: "looking" }]);
  });
  /** In the panel one waits for the other. From the strip each goes off at once: there its words would be lost. */
  const ask = add && ((text: string) => {
    if (looking) return false;
    add(text);
    return true;
  });
  return { questions: list, ask, add };
}
