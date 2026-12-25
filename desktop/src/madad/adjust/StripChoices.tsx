// In the strip's head: how much help comes, and the four switches. The switches are the same choices as in Adjust, kept in one place.
// The level is the core's: what is painted is what the core says, never only what was pressed.
import { word, type WindowLang } from "../words";
import type { CallChoices } from "./choices";
import { Pick } from "./Pick";
import { SHOWN, Switch } from "./Switch";
import type { ChangeChoices } from "./useChoices";

export type Level = "captions" | "needed" | "every_line";

export const levelsIn = (lang: WindowLang) => [{ value: "captions", label: word("level.captionsOnly", lang) }, { value: "needed", label: word("level.whenNeeded", lang) }, { value: "every_line", label: word("level.everyLine", lang) }] as const;

export interface StripChoicesProps {
  lang: WindowLang;
  /** From the last call.state; null while nothing is known. */
  level: Level | null;
  /** Null while nothing can take it. */
  onLevel: ((level: Level) => void) | null;
  choices: CallChoices;
  onChange: ChangeChoices;
}

export function StripChoices({ lang, level, onLevel, choices, onChange }: StripChoicesProps) {
  return (
    <>
      <Pick label={word("L.level", lang)} value={level} options={levelsIn(lang)} onPick={(next) => onLevel?.(next)} reason={onLevel ? null : word("after.notYet", lang)} />
      <span className="mdf-gap" />
      <div className="mda-strip-switches" role="group" aria-label={word("L.show", lang)}>
        {SHOWN.map(([what, name]) => <Switch key={what} small label={word(name, lang)} on={choices[what]} onChange={(on) => onChange({ [what]: on })} />)}
      </div>
    </>
  );
}
