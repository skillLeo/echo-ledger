// The page after a call while it lives: the server still reads the call for some minutes, so it is asked again until it is through, and
// an answer to a card shows at once. An answer that did not arrive is asked for again, with what was typed.
import { useCallback, useEffect, useRef, useState } from "react";
import type { AfterData, Learned } from "./data";
import type { LearnedAnswer } from "./LearnedCards";

/** So long between two looks at a call that is still being read. */
export const AFTER_EVERY_MS = 10_000;

const SAYS: Record<LearnedAnswer["answer"], NonNullable<Learned["answer"]>> = { right: "right", fix: "fixed", not_important: "not_important" };

/** Why the server did not take what was typed; its own texts are English only. */
const WHY: Record<string, NonNullable<Learned["failed"]>["why"]> = { fix_needs_value: "value", fix_needs_day: "day" };
const codeOf = (error: unknown) => String((error as { code?: unknown } | null)?.code ?? "");

/** The answers to what was learned, on the page after a call and to what waits on the page before the next one. `again` asks for the page
 *  once more: after a correction, whose value the server reads, and when the fact was changed somewhere else meanwhile. */
export function useAnswers(send: (id: string, answer: LearnedAnswer) => Promise<unknown>, again?: () => void) {
  const [answers, setAnswers] = useState<Record<string, { answer: LearnedAnswer; failed?: Learned["failed"] }>>({});
  const at = useRef({ send, again });
  at.current = { send, again };
  const onAnswer = useCallback(async (id: string, answer: LearnedAnswer) => {
    const say = (failed?: Learned["failed"]) => setAnswers((all) => ({ ...all, [id]: { answer, failed } }));
    say();
    try {
      await at.current.send(id, answer);
      if (answer.answer === "fix") at.current.again?.();
    } catch (error) {
      const code = codeOf(error);
      say({ typed: answer.answer === "fix" ? answer.text : undefined, why: WHY[code] });
      if (code === "fact_changed") at.current.again?.();
    }
  }, []);
  const answered = (learned: Learned[]) => learned.map((one): Learned => {
    const mine = answers[one.id];
    // What the server says about it counts more than what was typed here: it has read the value.
    if (!mine || one.answer) return one;
    if (mine.failed) return { ...one, failed: mine.failed };
    return { ...one, text: mine.answer.answer === "fix" ? mine.answer.text : one.text, answer: SAYS[mine.answer.answer] };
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
  const again = useRef(() => {});
  useEffect(() => {
    let here = true;
    let next: ReturnType<typeof setTimeout>;
    let looks = 0;
    const look = async () => {
      clearTimeout(next);
      const mine = ++looks;
      // What is on the page stays there when a look fails.
      const now = await at.current.load().catch(() => null);
      // A later look is on its way: this one may be older than what was answered since.
      if (!here || mine !== looks) return;
      if (now) setData(now);
      if (!now || now.reading) next = setTimeout(() => void look(), AFTER_EVERY_MS);
    };
    again.current = () => { if (here) void look(); };
    void look();
    return () => { here = false; clearTimeout(next); };
  }, []);
  const { answered, onAnswer } = useAnswers(core.answer, () => again.current());
  return { data: data && { ...data, learned: answered(data.learned) }, onAnswer };
}
