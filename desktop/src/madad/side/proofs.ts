// Which proof stands open in the side panel, and what is said of each kind of it. A proof only shows; nothing here plays a sound or
// opens an address.
import { useEffect, useState } from "react";
import { dayText, timeText } from "../cards";
import { proofText } from "../cards/cardText";
import type { PrivacyKind } from "../frame/privacy";
import type { Proof, Side } from "../store/events";
import { useLineIds, useLineStore } from "../store/hooks";
import { RED, type StoredLine } from "../store/lineStore";
import { word, type WindowLang } from "../words";

/** A proof with words that were spoken, so with a sound. */
export type SpokenProof = Extract<Proof, { said_by: Side }>;
export const isSpoken = (proof: Proof): proof is SpokenProof => proof.kind === "this_call" || proof.kind === "call" || proof.kind === "voice_note";

/** A rule of the user is seen only where the system said that the window is left out of screen shares (D-25). */
export const mayOpen = (proof: Proof, privacy: PrivacyKind) => proof.kind !== "rule" || privacy === "private";

/** The open proof, or none. One that may not be seen any more goes at once and does not come back by itself: after the sign of the
 *  window changed, after another person or project was picked, and with the next call (`of`: what stands for this one). */
export function useOpenProof(privacy: PrivacyKind, file_id: string | undefined, { of, first }: { of?: unknown; first?: () => Proof | null } = {}) {
  const [open, setOpen] = useState<{ proof: Proof; file_id?: string; of?: unknown } | null>(() => { const proof = first?.(); return proof ? { proof, file_id, of } : null; });
  const proof = open && open.file_id === file_id && open.of === of && mayOpen(open.proof, privacy) ? open.proof : null;
  useEffect(() => { if (open && !proof) setOpen(null); }, [open, proof]);
  return { proof, open: (next: Proof) => setOpen({ proof: next, file_id, of }), close: () => setOpen(null) };
}

/** Two proofs with the same words are two proofs. */
export const proofId = (proof: Proof) => JSON.stringify(proof);

export function proofTitle(proof: Proof, lang: WindowLang, name?: string): string {
  switch (proof.kind) {
    case "this_call":
    case "call":
    case "voice_note":
      if (proof.said_by === "me") return word("side.whereMe", lang);
      return proof.said_by === "them" && name ? word("L.pfTitle", lang, { name }) : word("side.whereAny", lang);
    case "document":
      return word("side.written", lang);
    case "calendar":
      return word("side.calendar", lang);
    case "web":
      return word("side.web", lang);
    case "rule":
      return word("proof.rule", lang);
    default:
      return word("side.yourWord", lang);
  }
}

/** "2026-12-25T11:09:41+03:00" as a day where it was written: is it today there? */
function isToday(at: string, now: number) {
  const zone = /([+-])(\d{2}):?(\d{2})$/.exec(at);
  const shift = zone ? (zone[1] === "-" ? -1 : 1) * (Number(zone[2]) * 60 + Number(zone[3])) * 60_000 : 0;
  return new Date(now + shift).toISOString().slice(0, 10) === at.slice(0, 10);
}

/** Under the title: where and when. */
export function proofAbout(proof: Proof, lang: WindowLang, now: number): string | undefined {
  if (proof.kind === "rule" || proof.kind === "calendar") return undefined;
  if (proof.kind === "web") {
    const at = proof.checked_at ?? "";
    const time = timeText(at.slice(11, 16), lang);
    if (time && isToday(at, now)) return word("side.checkedToday", lang, { time });
    const day = dayText(at.slice(0, 10), lang, { short: true, year: true });
    return day && word("proof.checked", lang, { when: day });
  }
  if (proof.kind === "document") {
    const day = proof.at && dayText(proof.at.slice(0, 10), lang, { short: true, year: true });
    return [proofText(proof, lang)?.source, day].filter(Boolean).join(" · ");
  }
  return proofText(proof, lang)?.source;
}

/** One line beside the quote. */
export interface SpokenLine {
  said_by: Side;
  start_ms: number;
  text: string;
  /** "" when nobody knows it. */
  lang: string;
  /** Something in it was not heard clearly. */
  unsure?: boolean;
}
export interface Around {
  before?: SpokenLine;
  after?: SpokenLine;
}

function spokenLine(line: StoredLine | undefined): SpokenLine | undefined {
  if (!line || line.gone || line.record.state === "moving" || !line.record.shown.text) return undefined;
  const { side, start_ms, shown, lang = "", facts } = line.record;
  return { said_by: side, start_ms, text: shown.text, lang, unsure: facts.some((fact) => RED.has(fact.state)) || undefined };
}

/** The finished lines of this call right before and after a proof's line, as they stand when it is opened. */
export function useAround(proof: Proof | null): Around | undefined {
  const store = useLineStore();
  const ids = useLineIds();
  if (proof?.kind !== "this_call") return undefined;
  const at = ids.indexOf(proof.line_id);
  if (at < 0) return undefined;
  const next = (step: 1 | -1) => {
    for (let n = at + step; n >= 0 && n < ids.length; n += step) {
      const line = spokenLine(store.line(ids[n]));
      if (line) return line;
    }
    return undefined;
  };
  return { before: next(-1), after: next(1) };
}
