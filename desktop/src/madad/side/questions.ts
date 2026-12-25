// The questions our user asked in this call and what came back. One is on its way at a time: an answer does not say which question it
// is for, and under a wrong question it would say something else.
import { useEffect, useState } from "react";
import type { Payloads, Say } from "../store/events";

/** When no answer came for so long, nothing was found. A later one still takes its place. */
export const ANSWER_MS = 20_000;

export interface Question {
  id: string;
  /** Missing: the answer came by itself, to a question of the other side. */
  text?: string;
  state: "looking" | "unsure" | "answered";
  say?: Say;
}

/** Why a sentence was taken away because it is not right any more. For every other reason it only made room. */
const NOT_TRUE: ReadonlySet<string> = new Set(["wrong", "fact_changed", "line_gone", "file_changed"] satisfies Payloads["say.gone"]["reason"][]);

let asked = 0;

export function withAnswer(list: readonly Question[], say: Say): readonly Question[] {
  if (say.purpose !== "answer" || list.some((one) => one.say?.id === say.id)) return list;
  const last = list[list.length - 1];
  if (last && !last.say && last.text !== undefined) return [...list.slice(0, -1), { ...last, state: "answered", say }];
  return [...list, { id: say.id, state: "answered", say }];
}

/** An answer that is not true any more leaves; the question stays, without one. */
export const without = (list: readonly Question[], id: string): readonly Question[] =>
  list.flatMap((one) => (one.say?.id !== id ? one : one.text === undefined ? [] : { ...one, state: "unsure" as const, say: undefined }));

export interface QuestionsOf {
  /** The sentence that stands in the strip. */
  say: Say | undefined;
  /** The last sentence that was taken away, and why. */
  gone?: Payloads["say.gone"];
  /** Answers about one person or project are never shown beside another. */
  file_id: string | undefined;
  onAsk: ((text: string) => void) | null;
}

export function useQuestions({ say, gone, file_id, onAsk }: QuestionsOf) {
  const [now, setNow] = useState<{ file_id?: string; list: readonly Question[] }>({ file_id, list: [] });
  const list = now.file_id === file_id ? now.list : [];
  const change = (next: (list: readonly Question[]) => readonly Question[]) => setNow((old) => ({ file_id, list: next(old.file_id === file_id ? old.list : []) }));
  const looking = list.find((one) => one.state === "looking")?.id;
  useEffect(() => { if (say && (say.file_id === undefined || say.file_id === file_id)) change((old) => withAnswer(old, say)); }, [say, file_id]);
  useEffect(() => { if (gone && NOT_TRUE.has(gone.reason)) change((old) => without(old, gone.id)); }, [gone]);
  useEffect(() => {
    if (!looking) return;
    const end = setTimeout(() => change((old) => old.map((one) => (one.id === looking ? { ...one, state: "unsure" } : one))), ANSWER_MS);
    return () => clearTimeout(end);
  }, [looking]);
  const ask = onAsk && ((text: string) => {
    if (looking) return false;
    change((old) => [...old, { id: `asked-${(asked += 1)}`, text, state: "looking" }]);
    onAsk(text);
    return true;
  });
  return { questions: list, ask };
}
