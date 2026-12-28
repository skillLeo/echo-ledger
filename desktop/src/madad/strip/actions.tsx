// The buttons of the strip. Each says what it does with a callback; one whose work cannot be done now stays in its place, grey, with the
// reason. A press asks once: the button waits until the card or the sentence it belongs to has changed.
import { useEffect, useState } from "react";
import { IconButton } from "../frame/BarButton";
import { Act } from "../pages/Act";
import type { Fact, Proof, Say, Why } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import { answersOf, inDigits, type Card, type Digits } from "./shown";

/** Null: cannot be done now. */
export interface StripActions {
  onNotImportant: ((card: Card) => void) | null;
  /** The card is a mistake. It goes as with "Not important", and is counted against its check. */
  onWrong: ((card: Card) => void) | null;
  /** The right reading of an open question: its place in the fact's readings. */
  onPick: ((why: Why, reading: number) => void) | null;
  /** Another day than the one that is off. Null: the days are only shown. */
  onDay: ((card: Card, date: string) => void) | null;
  /** Plays the open words again. */
  onHearAgain: ((why: Why) => void) | null;
  onHear: ((proof: Proof) => void) | null;
  onOpen: ((proof: Proof) => void) | null;
  onAnother: ((say: Say) => void) | null;
  onCopy: ((text: string) => void) | null;
  /** What the user wants to say or know; empty for any good answer. */
  onAsk: ((text: string) => void) | null;
  /** What was said in the last minute, in a few points. */
  onMissed: (() => void) | null;
}

/** Whether the button "Help me answer" is there. It wants any good answer to their newest line, and 1 of 15 came (27 December 2026): after
 *  the other presses nothing happened. The relay has the same switch (HELP_ME, services/assist-relay/src/checks/run.rs). The sentences at
 *  cards, "What did I miss?" and what our user writes do not go by it. Only a build with VITE_MADAD_ALL_ON has it: the owner's own trial. */
export const HELP_ME: boolean = import.meta.env.VITE_MADAD_ALL_ON === "1";

export const NO_ACTIONS: StripActions = { onNotImportant: null, onWrong: null, onPick: null, onDay: null, onHearAgain: null, onHear: null, onOpen: null, onAnother: null, onCopy: null, onAsk: null, onMissed: null };

/** When nothing answers a press for so long, it can be pressed again. */
export const PRESS_AGAIN_MS = 5000;
const COPIED_MS = 1500;
/** When no point of the last minute came for so long, there is nothing to tell. */
export const NOTHING_MS = 5000;

/** On after a press, for a while or until `id` is another one. */
function usePressed(id: string | undefined, ms: number): [boolean, () => void] {
  const [pressed, setPressed] = useState<{ id?: string } | null>(null);
  useEffect(() => {
    if (!pressed) return;
    const end = setTimeout(() => setPressed(null), ms);
    return () => clearTimeout(end);
  }, [pressed, ms]);
  return [pressed !== null && pressed.id === id, () => setPressed({ id })];
}

const notYet = (can: unknown, lang: WindowLang) => (can ? null : word("after.notYet", lang));

/** The two ways to wave a card away: it is a mistake, or it does not matter now. Either takes it, so only the first press counts. */
export function Away({ card, lang, onWrong, onNotImportant }: { card: Card; lang: WindowLang } & Pick<StripActions, "onWrong" | "onNotImportant">) {
  const [pressed, press] = usePressed(card.id, PRESS_AGAIN_MS);
  const button = (name: WordKey, onPress: ((card: Card) => void) | null) => (
    <Act look="quiet" tip="below" busy={pressed} reason={notYet(onPress, lang)} onPress={() => { if (pressed) return; press(); onPress?.(card); }}>{word(name, lang)}</Act>
  );
  return <>{button("card.wrong", onWrong)}{button("L.notImp", onNotImportant)}</>;
}

/** "15%" · "50%" · Hear it again. */
export function Answers({ card, fact, lang, digits, onPick, onHearAgain }: { card: Card; fact: Fact | undefined; lang: WindowLang; digits: Digits } & Pick<StripActions, "onPick" | "onHearAgain">) {
  const [pressed, press] = usePressed(card.id, PRESS_AGAIN_MS);
  const { why } = card;
  if (!why) return null;
  return (
    <span className="mds-answers">
      {answersOf(fact, lang).map(({ reading, text }) => (
        <Act key={reading} look="outlined" busy={pressed} reason={notYet(onPick, lang)} onPress={() => { if (pressed) return; press(); onPick?.(why, reading); }}><bdi>{inDigits(text, lang, digits)}</bdi></Act>
      ))}
      <Act look="outlined" icon="play" reason={notYet(onHearAgain, lang)} onPress={() => onHearAgain?.(why)}>{word("strip.hearAgain", lang)}</Act>
    </span>
  );
}

/** "What did I miss?", asked and not answered yet, or without an answer. A sentence that comes is the answer. */
export function useMissed(say: Say | undefined, onMissed: StripActions["onMissed"]) {
  const [now, setNow] = useState<"asked" | "nothing" | null>(null);
  useEffect(() => { if (say) setNow(null); }, [say]);
  useEffect(() => {
    if (now !== "asked") return;
    const end = setTimeout(() => setNow("nothing"), NOTHING_MS);
    return () => clearTimeout(end);
  }, [now]);
  return { now, ask: () => { if (now === "asked") return; setNow("asked"); onMissed?.(); } };
}

export function MissedButton({ lang, asked, why, onPress }: { lang: WindowLang; asked: boolean; why: string | null; onPress: () => void }) {
  return <Act look="quiet" tip="below" busy={asked} reason={why} onPress={onPress}>{word("phone.missed", lang)}</Act>;
}

/** What can be done with a proof: its sound is played, a document opens at its page. A rule has no sound, and an address from an answer
 *  is never opened from here. */
export function ProofButton({ proof, lang, onHear, onOpen }: { proof: Proof | undefined; lang: WindowLang } & Pick<StripActions, "onHear" | "onOpen">) {
  if (proof?.kind === "document") return <Act look="tint" icon="doc" label={`${word("L.open", lang)}: ${proof.name}`} reason={notYet(onOpen, lang)} onPress={() => onOpen?.(proof)}>{word("L.open", lang)}</Act>;
  const spoken = proof?.kind === "this_call" || ((proof?.kind === "call" || proof?.kind === "voice_note") && proof.playable);
  if (!proof || !spoken) return null;
  return <Act look="tint" icon="play" label={`${word("L.hear", lang)}: ${proof.quote}`} reason={notYet(onHear, lang)} onPress={() => onHear?.(proof)}>{word("L.hear", lang)}</Act>;
}

/** Another sentence, and this one copied. A note for the user alone is nothing to say, so it has neither. `used`: no other one can come in
 *  this call. */
export function SayButtons({ say, lang, used, onAnother, onCopy }: { say: Say; lang: WindowLang; used?: boolean } & Pick<StripActions, "onAnother" | "onCopy">) {
  const [asked, ask] = usePressed(say.id, PRESS_AGAIN_MS);
  const [copied, copy] = usePressed(say.id, COPIED_MS);
  const { text } = say;
  if (!text) return null;
  return (
    <>
      <IconButton icon="again" label={word("L.another", lang)} reason={used ? word("strip.usedUp", lang) : notYet(onAnother, lang)} busy={asked} onPress={() => { if (asked) return; ask(); onAnother?.(say); }} />
      <Act look="outlined" tip="below" icon={copied ? "check" : "copy"} reason={notYet(onCopy, lang)} onPress={() => { copy(); onCopy?.(text); }}>{word(copied ? "strip.copied" : "strip.copy", lang)}</Act>
    </>
  );
}
