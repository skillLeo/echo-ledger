// The page after a call while it lives: the server still reads the call for some minutes, so it is asked again until it is through, and
// an answer to a card shows at once. An answer that did not arrive is asked for again, with what was typed.
import { useCallback, useEffect, useRef, useState } from "react";
import type { AfterData, Learned } from "./data";
import type { LearnedAnswer } from "./LearnedCards";

/** So long between two looks at a call that is still being read. */
export const AFTER_EVERY_MS = 10_000;

const SAYS: Record<LearnedAnswer["answer"], NonNullable<Learned["answer"]>> = { right: "right", fix: "fixed", not_important: "not_important" };

/** The answers to what was learned, on the page after a call and to what waits on the page before the next one. */
export function useAnswers(send: (id: string, answer: LearnedAnswer) => Promise<unknown>) {
  const [answers, setAnswers] = useState<Record<string, { answer: LearnedAnswer; failed: boolean }>>({});
  const at = useRef(send);
  at.current = send;
  const onAnswer = useCallback(async (id: string, answer: LearnedAnswer) => {
    const say = (failed: boolean) => setAnswers((all) => ({ ...all, [id]: { answer, failed } }));
    say(false);
    try {
      await at.current(id, answer);
    } catch {
      say(true);
    }
  }, []);
  const answered = (learned: Learned[]) => learned.map((one): Learned => {
    const mine = answers[one.id];
    if (!mine) return one;
    const typed = mine.answer.answer === "fix" ? mine.answer.text : undefined;
    return mine.failed ? { ...one, failed: { typed } } : { ...one, text: typed ?? one.text, answer: SAYS[mine.answer.answer] };
  });
  return { answered, onAnswer };
}

export interface AfterCore {
  load: () => Promise<AfterData>;
  answer: (id: string, answer: LearnedAnswer) => Promise<unknown>;
}

/** Null until the first answer is there. */
export function useAfter(core: AfterCore) {
  const [data, setData] = useState<AfterData | null>(null);
  const at = useRef(core);
  at.current = core;
  useEffect(() => {
    let here = true;
    let next: ReturnType<typeof setTimeout>;
    const look = async () => {
      // What is on the page stays there when a look fails.
      const now = await at.current.load().catch(() => null);
      if (!here) return;
      if (now) setData(now);
      if (!now || now.reading) next = setTimeout(() => void look(), AFTER_EVERY_MS);
    };
    void look();
    return () => { here = false; clearTimeout(next); };
  }, []);
  const { answered, onAnswer } = useAnswers(core.answer);
  return { data: data && { ...data, learned: answered(data.learned) }, onAnswer };
}
