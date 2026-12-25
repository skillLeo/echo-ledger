// Before a call: what should stay of it. Two choices, and one line that says what the chosen one keeps. It stands above the step
// "Everybody said yes", because that step asks the others for exactly this.
import { useId } from "react";
import { Pick } from "../adjust/Pick";
import { word, type WindowLang } from "../words";
import { sayIt, type Keep, type ReadOnlySays } from "./said";

export interface KeepChoiceProps {
  lang: WindowLang;
  keep: Keep;
  says?: ReadOnlySays | null;
  onKeep: (keep: Keep) => void;
}

export function KeepChoice({ lang, keep, says = null, onKeep }: KeepChoiceProps) {
  const about = useId();
  const ask = word("readOnly.ask", lang);
  return (
    <section className="mdk" aria-label={ask}>
      <div className="mdk-row">
        <h3>{ask}</h3>
        {/* While it starts the choice stays where it is: Stop takes it back, not a press beside it. */}
        <Pick label={ask} value={keep} onPick={onKeep} reasonId={says === "opening" ? about : undefined}
          options={[{ value: "recording", label: word("readOnly.record", lang) }, { value: "nothing", label: word("readOnly.name", lang) }]} />
      </div>
      <p className="mdk-quiet" role="status">{word(keep === "nothing" ? "readOnly.more" : "readOnly.record.more", lang)}</p>
      {/* Always there, so that what comes into it is read aloud. */}
      <p className="mdk-says" id={about} role="status">{says && sayIt(says, lang)}</p>
    </section>
  );
}
