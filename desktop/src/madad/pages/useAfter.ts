// The page after a call while it lives: the server still reads the call for some minutes, so it is asked again until it is through, and
// an answer to a card shows at once. An answer that did not arrive is asked for again, with what was typed.
import { useCallback, useEffect, useRef, useState } from "react";
import type { AfterData, Learned } from "./data";
import type { LearnedAnswer } from "./LearnedCards";

/** So long between two looks at a call that is still being read; after some minutes (or offline) once a minute is enough. */
export const AFTER_EVERY_MS = 10_000;
export const AFTER_LATER_MS = 60_000;
const OFTEN = 18;

const SAYS: Record<LearnedAnswer["answer"], NonNullable<Learned["answer"]>> = { right: "right", fix: "fixed", not_important: "not_important" };

/** Why the server did not take what was typed; its own texts are English only. */
const WHY: Record<string, NonNullable<Learned["failed"]>["why"]> = { fix_needs_value: "value", fix_needs_day: "day" };
const codeOf = (error: unknown) => String((error as { code?: unknown } | null)?.code ?? "");
/** In Trash, deleted, or not for this person: asking again brings nothing. */
const isGone = (error: unknown) => [403, 404].includes(Number((error as { status?: unknown } | null)?.status)) || ["not_found", "not_allowed", "forbidden"].includes(codeOf(error));

/** The answers to what was learned, on the page after a call and to what waits on the page before the next one. `of`: the call or the file
 *  they belong to; for another one they start new. `again` asks for the page once more after each answer: the server reads the value of a
 *  correction, takes an answered promise from the other lists, and may know that the fact was changed somewhere else meanwhile. */
export function useAnswers(of: string, send: (id: string, answer: LearnedAnswer) => Promise<unknown>, again?: () => void) {
  const [given, setGiven] = useState<{ of: string; all: Record<string, { answer: LearnedAnswer; failed?: Learned["failed"] }> }>({ of, all: {} });
  const at = useRef({ of, send, again });
  at.current = { of, send, again };
  const onAnswer = useCallback(async (id: string, answer: LearnedAnswer) => {
    // An answer that comes back when another call is on the page changes nothing there.
    const here = () => at.current.of === of;
    const say = (failed?: Learned["failed"]) => here() && setGiven((old) => ({ of, all: { ...(old.of === of && old.all), [id]: { answer, failed } } }));
    say();
    try {
      await at.current.send(id, answer);
      if (here()) at.current.again?.();
    } catch (error) {
      const code = codeOf(error);
      say({ typed: answer.answer === "fix" ? answer.text : undefined, why: WHY[code] });
      if (code === "fact_changed" && here()) at.current.again?.();
    }
  }, [of]);
  const answered = (learned: Learned[]) => learned.map((one): Learned => {
    const mine = given.of === of ? given.all[one.id] : undefined;
    // What the server says about it counts more than what was typed here: it has read the value.
    if (!mine || one.answer) return one;
    if (mine.failed) return { ...one, failed: mine.failed };
    return { ...one, text: mine.answer.answer === "fix" ? mine.answer.text : one.text, answer: SAYS[mine.answer.answer] };
  });
  return { answered, onAnswer };
}

/** An error carries `code`, and `status` where the server answered. */
export interface AfterCore {
  load: () => Promise<AfterData>;
  answer: (id: string, answer: LearnedAnswer) => Promise<unknown>;
}

/** `call`: whose page it is; for another one it starts new. `data` is null until the first answer is there, and `gone` once the server says
 *  that there is no such call for this person (any more). */
export function useAfter(call: string, core: AfterCore) {
  const [page, setPage] = useState<{ call: string; data: AfterData | null; gone: boolean }>({ call, data: null, gone: false });
  const at = useRef(core);
  at.current = core;
  const again = useRef(() => {});
  useEffect(() => {
    let here = true;
    let next: ReturnType<typeof setTimeout>;
    let looks = 0;
    let waits = 0;
    const look = async () => {
      clearTimeout(next);
      const mine = ++looks;
      let gone = false;
      const now = await at.current.load().catch((error: unknown) => { gone = isGone(error); return null; });
      // Another call is on the page, or a later look is on its way: this one may be older than what was answered since.
      if (!here || mine !== looks) return;
      if (gone) return setPage({ call, data: null, gone });
      // What is on the page stays there when a look fails.
      if (now) setPage({ call, data: now, gone });
      if (!now || now.reading) next = setTimeout(() => void look(), waits++ < OFTEN ? AFTER_EVERY_MS : AFTER_LATER_MS);
    };
    again.current = () => { if (here) void look(); };
    void look();
    return () => { here = false; clearTimeout(next); };
  }, [call]);
  const { answered, onAnswer } = useAnswers(call, core.answer, () => again.current());
  const data = page.call === call ? page.data : null;
  return { data: data && { ...data, learned: answered(data.learned) }, gone: page.call === call && page.gone, onAnswer };
}
