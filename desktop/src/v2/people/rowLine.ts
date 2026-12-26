// "Client · 7 calls · 3 documents": what a person or project is and what there is of it, in one line. On the list of all of them and in the
// head of the call window, which loads nothing of the list's own look.
import type { PersonLabel, PersonRow } from "./data";
import type { WordKey, Words } from "./words";

export const LABEL_WORD: Record<PersonLabel, WordKey> = {
  client: "label.client", supplier: "label.supplier", developer: "label.developer", team: "label.team", project: "label.project", interview: "label.interview",
};

/** Teams and developers meet; the rest call; an interview is practised. */
export const manner = (label: PersonLabel | null) => (label === "team" || label === "developer" ? "meeting" : label === "interview" ? "interview" : "call");
const COUNT_WORD = { meeting: "meetings", interview: "practice", call: "calls" } as const;

export function rowLine(row: Pick<PersonRow, "parent" | "label" | "calls" | "voiceNotes" | "documents">, words: Words): string {
  return words.dots(row.parent, row.label && words.w(LABEL_WORD[row.label]), words.n(COUNT_WORD[manner(row.label)], row.calls), !!row.voiceNotes && words.n("voiceNotes", row.voiceNotes), words.n("documents", row.documents));
}
