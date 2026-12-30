// The page after a call while it lives: the server still reads the call for some minutes, so it is asked again until it is through, and
// an answer to a card shows at once. An answer that did not arrive is asked for again, with what was typed.
import { useCallback, useEffect, useRef, useState } from "react";
import type { AfterData, Known, Learned } from "./data";
import type { LearnedAnswer } from "./LearnedCards";
import type { Typed } from "./typed";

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

/** What our user said here about one point. */
export interface Given {
  answer: LearnedAnswer;
  /** What the server said about it at that moment. */
  over?: string;
  /** `refused`: it changed nothing on the server. `lost`: nobody knows whether it arrived. */
  is: "going" | "saved" | "refused" | "lost";
  failed?: Learned["failed"];
}
const saidOf = ({ answer, now }: Learned) => `${answer} ${now}`;

/** The answers to what was learned, on the page after a call and to what waits on the page before the next one. `of`: the call or the file
 *  they belong to; for another one they start new. `again` asks for the page once more after each answer: the server reads the value of a
 *  correction, takes an answered promise from the other lists, and may know that the fact was changed somewhere else meanwhile. `typed`: where
 *  words that could not be saved stay when the window is closed and opened again. */
export function useAnswers(of: string | null, send: (id: string, answer: LearnedAnswer) => Promise<unknown>, again?: () => void, typed?: Pick<Typed, "lost"> | null) {
  const [given, setGiven] = useState<{ of: string | null; all: Record<string, Given> }>({ of, all: {} });
  const at = useRef({ of, send, again, points: {} as Record<string, Learned> });
  at.current = { of, send, again, points: {} };
  const onAnswer = useCallback(async (id: string, answer: LearnedAnswer) => {
    const point = at.current.points[id];
    // An answer that comes back when another call is on the page changes nothing there.
    const here = () => at.current.of === of;
    const say = (is: Given["is"], failed?: Learned["failed"]) => {
      const mine: Given = { answer, over: point && saidOf(point), is, failed };
      if (failed?.typed === undefined) typed?.lost.delete(id);
      else typed?.lost.set(id, mine);
      if (here()) setGiven((old) => ({ of, all: { ...(old.of === of && old.all), [id]: mine } }));
    };
    say("going");
    try {
      // For a value that was corrected already it is too late: the answer is about the one that took its place.
      await at.current.send(point?.now ?? id, answer);
      say("saved");
      if (here()) at.current.again?.();
    } catch (error) {
      const code = codeOf(error);
      say(code === "fact_changed" || WHY[code] ? "refused" : "lost", { typed: answer.answer === "fix" ? answer.text : undefined, why: WHY[code] });
      if (code === "fact_changed" && here()) at.current.again?.();
    }
  }, [of, typed]);
  const mineOf = (id: string) => (given.of === of ? given.all[id] : undefined) ?? typed?.lost.get(id);
  const answered = (learned: Learned[]) => learned.map((one): Learned => {
    at.current.points[one.id] = one;
    const mine = mineOf(one.id);
    if (!mine) return one;
    // What the server says about it since then counts more than what was typed here: it has read the value.
    const isNew = one.answer !== undefined && saidOf(one) !== mine.over;
    if (!mine.failed) return isNew ? one : { ...one, text: mine.answer.answer === "fix" ? mine.answer.text : one.text, answer: SAYS[mine.answer.answer], unchecked: undefined };
    // Typed words that were not saved stay, whatever else was answered. When nobody knows whether they arrived, a new "fixed" says that they did.
    const stays = mine.failed.typed !== undefined && !(mine.is === "lost" && isNew && one.answer === "fixed");
    return one.answer && !stays ? one : { ...one, answer: undefined, failed: mine.failed };
  });
  /** A correction of our user that is on its way, or was not saved. */
  const isUnsaved = (id: string) => { const mine = mineOf(id); return mine?.answer.answer === "fix" && mine.is !== "saved"; };
  /** The same for what stands in a list with a mark: the answer shows in its place until the page came again. */
  const looked = <T extends Known>(known: T[]) => known.map((one): T => (one.look ? { ...one, look: answered([one.look])[0] } : one));
  return { answered, looked, onAnswer, isUnsaved };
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

/** The server's lists are cut to a few, and an answered promise leaves them. A point that our user is correcting keeps its place all the same:
 *  its words would go with it. */
function keep<T extends Known>(now: T[], before: T[] = [], isBusy: (id: string) => boolean): T[] {
  const all = now.filter(({ id }) => !(isBusy(id) && before.some((one) => one.id === id)));
  before.forEach((one, n) => { if (isBusy(one.id)) all.splice(n, 0, now.find(({ id, look }) => id === one.id && (look || !one.look)) ?? one); });
  return all;
}

/** `call`: whose page it is, null while no call is over. `typed`: what is being typed on it. */
export function useAfter<T>(call: string | null, core: AfterCore<T>, typed?: Pick<Typed, "text" | "lost"> | null) {
  const { data: answer, gone, again } = useLooks(call, core.load, (now) => core.read(now).reading);
  const { answered, looked, onAnswer, isUnsaved } = useAnswers(call, core.answer, again, typed);
  const last = useRef<{ call: string | null; page: AfterData | null }>({ call, page: null });
  const before = last.current.call === call ? last.current.page : null;
  const isBusy = (id: string) => typed?.text(id) !== undefined || isUnsaved(id);
  const now = answer === null ? null : core.read(answer);
  const page = now && { ...now, heard: now.heard && keep(now.heard, before?.heard, isBusy), open: keep(now.open, before?.open, isBusy), learned: keep(now.learned, before?.learned, isBusy).slice(0, 5) };
  last.current = { call, page };
  return { data: page && { ...page, heard: page.heard && looked(page.heard), open: looked(page.open), learned: answered(page.learned) }, gone, onAnswer, again };
}
