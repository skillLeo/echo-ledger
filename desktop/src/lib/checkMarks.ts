// "Check amount" (GT-02): a translated line whose number, amount, percent, date or time still differs from what was said
// carries a mark with the original's words. The mark says "check", never "wrong": the translation may be right. The words
// and the plain-text form are the server's own (App\Services\Views\CheckMarks), so a copy reads the same from every app.
// Nothing here is logged: `heard` is what somebody said.
import type { TranscriptView, TranscriptViewsState, ViewCheck } from "./ipc";

/** The mark's words in English, as they stand in the catalogue, by kind; every other kind (amount, percent, duration) is an amount. */
export type CheckLabel = "Check amount" | "Check number" | "Check date" | "Check time";
const LABELS: Readonly<Record<string, CheckLabel>> = { number: "Check number", code: "Check number", date: "Check date", month: "Check date", time: "Check time" };

export const checkLabel = (kind: string): CheckLabel => (Object.hasOwn(LABELS, kind) ? LABELS[kind] : "Check amount");

const isPlace = (at: unknown): at is [number, number] => Array.isArray(at) && at.length === 2 && at.every((n) => Number.isInteger(n));

/** Words of a line on one line, without the pieces of an unsure mark ("[?fifteen] thousand" starts inside it); null for none. */
function plainWords(words: unknown): string | null {
  if (typeof words !== "string") return null;
  return words.replace(/\|[^\]]*\]|\[\?|[[\]]/g, "").replace(/\s+/g, " ").trim() || null;
}

/** What to check in line `i` of the view shown; empty when nothing is, for the original words and from an older server. */
export function checksOf(views: TranscriptViewsState | null | undefined, view: TranscriptView | "original" | null, i: number): ViewCheck[] {
  if (!views || views.status !== "ready" || !view || view === "original") return [];
  const line: unknown = views.check?.[view]?.[i];
  if (!Array.isArray(line)) return [];
  return (line as Partial<ViewCheck>[]).filter((c) => typeof c?.kind === "string")
    .map((c) => ({ kind: c.kind!, heard: plainWords(c.heard), shown: plainWords(c.shown), at: isPlace(c.at) ? c.at : null }));
}

/** What the mark says, each thing once; a label alone (the translation added a number) is left out beside the same label with words. */
export function checkNotes(checks: readonly ViewCheck[]): { label: CheckLabel; heard: string | null }[] {
  const notes = new Map(checks.map((c) => [`${checkLabel(c.kind)}\n${c.heard ?? ""}`, { label: checkLabel(c.kind), heard: c.heard }]));
  const all = [...notes.values()];
  return all.filter((n) => n.heard !== null || !all.some((other) => other.heard !== null && other.label === n.label));
}

/**
 * The mark behind a copied line: " [Check amount: پندرہ ہزار روپے]", "" with nothing to check. In English, as the other
 * marks and every exported file. The original's words keep their own direction for a person's eyes (first-strong
 * isolates); a copy for an AI goes without those invisible characters.
 */
export function checkText(checks: readonly ViewCheck[], forAi = false): string {
  if (!checks.length) return "";
  const said = (heard: string) => (forAi ? heard : `\u2068${heard}\u2069`);
  return ` [${checkNotes(checks).map((n) => (n.heard === null ? n.label : `${n.label}: ${said(n.heard)}`)).join("; ")}]`;
}

/** `text`, which starts at `from` in its line, cut at the places to check (counted in UTF-16 units, as strings here are). */
export function doubtPieces(text: string, from: number, checks: readonly ViewCheck[]): { text: string; doubt: boolean }[] {
  const out: { text: string; doubt: boolean }[] = [];
  let pos = 0;
  for (const [a, b] of checks.flatMap((c) => (c.at ? [c.at] : [])).sort((x, y) => x[0] - y[0])) {
    const start = Math.max(pos, a - from);
    const end = Math.min(text.length, b - from);
    if (end <= start) continue;
    if (start > pos) out.push({ text: text.slice(pos, start), doubt: false });
    out.push({ text: text.slice(start, end), doubt: true });
    pos = end;
  }
  if (pos < text.length) out.push({ text: text.slice(pos), doubt: false });
  return out;
}
