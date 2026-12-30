// "Read only, keep nothing" in the real call window: the choice on the page before a call, and what stands in the strip's place during
// one. Both show what the core says (useReadOnly) and report presses to it.
import type { ReactNode } from "react";
import type { FrameSize } from "../frame/size";
import { word, type WindowLang } from "../words";
import { TheirYes } from "../yes/TheirYes";
import { YesStep } from "../yes/YesStep";
import { KeepChoice } from "./KeepChoice";
import { ReadOnlyStrip, ReadOnlyWaits } from "./ReadOnlyStrip";
import { sayIt } from "./said";
import type { ReadOnlyCore } from "./useReadOnly";

/** Whether the choice stands before a call: it is offered, or there is something to say about the one before. */
export const hasChoice = ({ facts, now }: ReadOnlyCore): boolean => facts !== null && (facts.offered || now !== null || facts.says !== null);

/** Why Start is grey while such a call has not begun; null when none is chosen. */
export const readWaits = ({ facts, now }: ReadOnlyCore, lang: WindowLang): string | null =>
  now?.moment !== "before" ? null : facts?.says ? sayIt(facts.says, lang) : word("yes.startWhy", lang);

export interface LiveKeepProps {
  lang: WindowLang;
  read: ReadOnlyCore;
  /** The core refused a press. */
  onFailed: (why: unknown) => void;
  /** The window steps aside. */
  onNotYet: () => void;
  /** What a recording has to wait for. */
  children?: ReactNode;
}

export function LiveKeep({ lang, read, onFailed, onNotYet, children }: LiveKeepProps) {
  const { facts, now } = read;
  if (!facts) return children;
  const tries = (press: () => Promise<void>) => () => void press().catch(onFailed);
  const [choose, end] = [tries(read.choose), tries(read.end)];
  return (
    <KeepChoice lang={lang} keep={now ? "nothing" : "recording"} says={facts.says} onKeep={(keep) => (keep === "nothing" ? choose() : end())} onStop={end}>
      {now ? (
        <YesStep lang={lang} step={{ kind: "read_only", answers: [{ question: "translate", yes: false }], refused: facts.refused }}
          onYes={tries(read.yes)} onNo={tries(read.no)} onAskAgain={tries(read.askAgain)} onNotYet={onNotYet} />
      ) : children}
    </KeepChoice>
  );
}

export interface LiveReadOnlyStripProps {
  lang: WindowLang;
  as: FrameSize["strip"];
  read: ReadOnlyCore;
  onFailed: (why: unknown) => void;
  /** Reading stopped: now everybody is asked for the recording. */
  onRecord: () => void;
}

export function LiveReadOnlyStrip({ lang, as, read, onFailed, onRecord }: LiveReadOnlyStripProps) {
  const asks = read.facts?.asks ?? false;
  if (read.now?.moment === "before" && !asks) return <ReadOnlyWaits lang={lang} as={as} />;
  return <ReadOnlyStrip lang={lang} as={as} asks={asks} untranslated={read.facts?.untranslated ?? false} onGoOn={() => void read.keepReading().catch(onFailed)} onRecord={() => void read.stopAndRecord().then(onRecord, onFailed)} />;
}

/** When it was pressed that everybody said yes to what is read now. Null: no sign of it stands beside the privacy sign. */
export const readYesAt = ({ facts, now }: ReadOnlyCore): number | null => (now === null || now.moment === "before" ? null : facts?.yesAt ?? null);

/** That sign. "Someone said no" ends the reading. */
export function LiveReadOnlyYes({ lang, read, onFailed }: Pick<LiveKeepProps, "lang" | "read" | "onFailed">) {
  const at = readYesAt(read);
  if (at === null) return null;
  return <TheirYes lang={lang} kind="read_only" pressed={new Date(at)} onNo={() => void read.end().catch(onFailed)} />;
}
