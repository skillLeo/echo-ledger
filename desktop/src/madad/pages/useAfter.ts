// The page after a call while it lives: the server still reads the call for some minutes, so it is asked again until it is through, and
// an answer to a card shows at once. An answer that did not arrive is asked for again, with what was typed.
import { useCallback, useEffect, useRef, useState } from "react";
import type { AfterData, Known, Learned } from "./data";
import type { LearnedAnswer } from "./LearnedCards";

/** So long between two looks at a call that is still being read; after some minutes (or offline) once a minute is enough. */
export const AFTER_EVERY_MS = 10_000;
export const AFTER_LATER_MS = 60_000;
const OFTEN = 18;

const SAYS: Record<LearnedAnswer["answer"], NonNullable<Learned["answer"]>> = { right: "right", fix: "fixed", not_important: "not_important" };

/** Why the server did not take what was typed; its own texts are English only. */
const WHY: Record<string, NonNullable<Learned["failed"]>["why"]> = { fix_needs_value: "value", fix_needs_day: "day", fix_needs_included: "included" };
const codeOf = (error: unknown) => String((error as { code?: unknown } | null)?.code ?? "");
/** In Trash, deleted, or not for this person: asking again brings nothing. */
const isGone = (error: unknown) => [403, 404].includes(Number((error as { status?: unknown } | null)?.status)) || ["not_found", "not_allowed", "forbidden"].includes(codeOf(error));

/** The answers to what was learned, on the page after a call and to what waits on the page before the next one. `of`: the call or the file
 *  they belong to; for another one they start new. `again` asks for the page once more after each answer: the server reads the value of a
 *  correction, takes an answered promise from the other lists, and may know that the fact was changed somewhere else meanwhile. */
export function useAnswers(of: string | null, send: (id: string, answer: LearnedAnswer) => Promise<unknown>, again?: () => void) {
  const [given, setGiven] = useState<{ of: string | null; all: Record<string, { answer: LearnedAnswer; failed?: Learned["failed"] }> }>({ of, all: {} });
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
    return { ...one, text: mine.answer.answer === "fix" ? mine.answer.text : one.text, answer: SAYS[mine.answer.answer], unchecked: undefined };
  });
  /** The same for what stands in a list with a mark: the answer shows in its place until the page came again. */
  const looked = <T extends Known>(known: T[]) => known.map((one): T => (one.look ? { ...one, look: answered([one.look])[0] } : one));
  return { answered, looked, onAnswer };
}

export interface Looks<T> {
  data: T | null;
  gone: boolean;
  again: () => void;
}

/** What the server says about `of` (a call, a file), asked again for as long as `goesOn` says that more may come. For another one it starts
 *  new; null asks nothing. `data` is null until the first answer is there, and `gone` once the server says that there is no such thing for
 *  this person (any more). */
export function useLooks<T>(of: string | null, load: () => Promise<T>, goesOn: (now: T) => boolean): Looks<T> {
  const [page, setPage] = useState<{ of: string | null; data: T | null; gone: boolean }>({ of, data: null, gone: false });
  const at = useRef({ load, goesOn });
  at.current = { load, goesOn };
  const next = useRef(() => {});
  useEffect(() => {
    if (of === null) return;
    let here = true;
    let later: ReturnType<typeof setTimeout>;
    let looks = 0;
    let waits = 0;
    const look = async () => {
      clearTimeout(later);
      const mine = ++looks;
      let gone = false;
      const now = await at.current.load().catch((error: unknown) => { gone = isGone(error); return null; });
      // Another call is on the page, or a later look is on its way: this one may be older than what was answered since.
      if (!here || mine !== looks) return;
      if (gone) return setPage({ of, data: null, gone });
      // What is on the page stays there when a look fails.
      if (now !== null) setPage({ of, data: now, gone });
      if (now === null || at.current.goesOn(now)) later = setTimeout(() => void look(), waits++ < OFTEN ? AFTER_EVERY_MS : AFTER_LATER_MS);
    };
    next.current = () => { if (here) void look(); };
    void look();
    return () => { here = false; clearTimeout(later); };
  }, [of]);
  const again = useCallback(() => next.current(), []);
  return { data: page.of === of ? page.data : null, gone: page.of === of && page.gone, again };
}

/** An error carries `code`, and `status` where the server answered. */
export interface AfterCore<T> {
  load: () => Promise<T>;
  /** What the page shows of it, read again with every paint: a name can come later than the call. */
  read: (answer: T) => AfterData;
  answer: (id: string, answer: LearnedAnswer) => Promise<unknown>;
}

/** `call`: whose page it is, null while no call is over. */
export function useAfter<T>(call: string | null, core: AfterCore<T>) {
  const { data: answer, gone, again } = useLooks(call, core.load, (now) => core.read(now).reading);
  const { answered, looked, onAnswer } = useAnswers(call, core.answer, again);
  const data = answer === null ? null : core.read(answer);
  return { data: data && { ...data, heard: data.heard && looked(data.heard), open: looked(data.open), learned: answered(data.learned) }, gone, onAnswer, again };
}
