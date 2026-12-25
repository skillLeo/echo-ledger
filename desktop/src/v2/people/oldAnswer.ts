// The server's answer about earlier calls (docs/MADAD_API.md, MM-15c) as the page draws it. Every answer is the whole state.
import { OLD_OFFS, type OldCalls, type OldPrice } from "./oldCalls";

export interface OldAnswer {
  price: OldPrice;
  offer: OldPrice | null;
  credits_left_usd: number;
  left_out: number;
  done: number;
  waiting: number;
  asked?: boolean;
  failed: { why: string; calls: number }[];
  waits_for: string | null;
  questions: { recording_id: string; name: string; at: string | null; usd: number; voices: { voice: string; lines: { text: string; language: string | null; at_ms: number }[] }[] }[];
  off: { code: string; message: string } | null;
}

export function oldFrom(answer: OldAnswer): OldCalls {
  const { price, offer, off } = answer;
  return {
    price,
    offer: offer && offer.calls > 0 ? offer : null,
    creditsLeft: answer.credits_left_usd,
    leftOut: answer.left_out,
    done: answer.done,
    waiting: answer.waiting,
    ...(answer.asked !== undefined && { asked: answer.asked }),
    failed: answer.failed.filter((f) => f.calls > 0).map(({ why, calls }) => ({ why: why === "refused" ? "refused" : "try_again", calls })),
    waitsFor: answer.waits_for === null ? null : answer.waits_for === "credits" ? "credits" : "ai",
    // A voice without a line has nothing to know it by, so there is nothing to ask.
    ask: answer.questions.filter((q) => q.voices.length > 1 && q.voices.every((v) => v.lines.length > 0)).map((q) => ({
      callId: q.recording_id, name: q.name, at: q.at, usd: q.usd, voices: q.voices.map((v) => ({ id: v.voice, lines: v.lines.map((line) => ({ text: line.text, lang: line.language ?? "" })) })),
    })),
    off: off && (OLD_OFFS.find((code) => code === off.code) ?? "ai_unavailable"),
  };
}
