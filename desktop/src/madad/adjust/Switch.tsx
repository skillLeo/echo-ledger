// A switch with its words: the whole row is the button. On and off differ in place and fill, not in colour alone.
import type { WordKey } from "../words";
import type { CallChoices } from "./choices";

/** What can be shown or not, in the strip's head and in Adjust. */
export const SHOWN = [["original", "switch.original"], ["translation", "switch.translation"], ["check", "switch.check"], ["say", "switch.say"]] as const satisfies readonly (readonly [keyof CallChoices, WordKey])[];

export function Switch({ label, on, onChange, small = false }: { label: string; on: boolean; onChange: (on: boolean) => void; /** In the strip's head: the switch before its words. */ small?: boolean }) {
  return (
    <button type="button" role="switch" className={`mda-switch${small ? " mda-switch--small" : ""}`} aria-checked={on} onClick={() => onChange(!on)}>
      <span>{label}</span>
      <span className="mda-track" aria-hidden="true"><span className="mda-knob" /></span>
    </button>
  );
}
