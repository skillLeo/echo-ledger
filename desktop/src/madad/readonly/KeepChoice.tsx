// Before a call: what should stay of it. Two choices, and one line that says what the chosen one keeps. It stands above the step
// "Everybody said yes", because that step asks the others for exactly this.
import { useId, type ReactNode } from "react";
import { Pick } from "../adjust/Pick";
import { Act } from "../pages/Act";
import { word, type WindowLang } from "../words";
import { sayIt, type Keep, type ReadOnlySays } from "./said";

export interface KeepChoiceProps {
  lang: WindowLang;
  keep: Keep;
  says?: ReadOnlySays | null;
  onKeep: (keep: Keep) => void;
  /** Takes the start back while nothing is heard yet. */
  onStop: () => void;
  /** The step "Everybody said yes". It is gone while the call starts: its yes was said. */
  children?: ReactNode;
}

export function KeepChoice({ lang, keep, says = null, onKeep, onStop, children }: KeepChoiceProps) {
  const about = useId();
  const ask = word("readOnly.ask", lang);
  const opening = says === "opening";
  // While "Record" is chosen, what there is to say is about the call before: it was only read, or could not be. It must not stand under
  // what the next one keeps: "is saved" and "was not saved" would be one text.
  const last = keep === "recording" ? says : null;
  const next = last ? null : says;
  return (
    <>
      {/* Always there, so that what comes into it is read aloud. */}
      <p className="mdk-last" role="status">{last && sayIt(last, lang)}</p>
      <section className="mdk" aria-label={ask}>
        <div className="mdk-row">
          <h3>{ask}</h3>
          {/* While it starts the choice stays where it is: Stop takes it back, not a press beside it. */}
          <Pick label={ask} value={keep} onPick={onKeep} reasonId={opening ? about : undefined}
            options={[{ value: "recording", label: word("readOnly.record", lang) }, { value: "nothing", label: word("readOnly.name", lang) }]} />
        </div>
        <p className="mdk-quiet" role="status">{word(keep === "nothing" ? "readOnly.more" : "readOnly.record.more", lang)}</p>
        <div className="mdk-row">
          <p className="mdk-says" id={about} role="status">{next && sayIt(next, lang)}</p>
          {opening && <Act look="outlined" onPress={onStop}>{word("readOnly.stop", lang)}</Act>}
        </div>
      </section>
      {!opening && children}
    </>
  );
}
