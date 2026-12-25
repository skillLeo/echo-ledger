// "Hear it": the page asks, the core plays into the headphones (src-tauri/src/madad/hear.rs). The page itself never plays, and it tells
// the core only where the words were said, never the words. The core plays one proof at a time, so there is one of it here too: the
// strip, the tab Ask and the open proof show the same.
import { useEffect, useState, useSyncExternalStore } from "react";
import { api, type HearCannot, type HearProof, type HearReady } from "../../lib/ipc";
import type { Proof } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import type { ProofSound } from "./ProofPanel";
import { isSpoken, proofId, type SpokenProof } from "./proofs";

/** An open proof that cannot be heard is asked for again this often: headphones are put on, the connection comes back. */
export const ASK_AGAIN_MS = 3000;
const STEP_MS = 100;
/** With these, asking again can help. */
const MAY_CHANGE = new Set<HearCannot>(["headphones", "ask", "computer", "later"]);

interface Hearing {
  /** What plays, since when. */
  playing: { id: string; since: number } | null;
  /** The core's last answer about a proof. `unkept`: what the person said of its device could not be saved. */
  answer: ({ id: string; unkept?: boolean } & HearReady) | null;
}
let hearing: Hearing = { playing: null, answer: null };
/** The proof somebody wanted to hear while its device is still asked about. */
let wanted: string | null = null;
const watchers = new Set<() => void>();
const now = () => hearing;
function change(next: Partial<Hearing>) {
  hearing = { ...hearing, ...next };
  watchers.forEach((tell) => tell());
}
function watch(tell: () => void) {
  watchers.add(tell);
  return () => { watchers.delete(tell); };
}
/** The last press, until its sound has ended. An earlier one is not waited for any more. */
let waited: { id: string } | null = null;

/** What the core is asked. Null: nobody said it aloud, or the server has no sound of it. */
function askFor(proof: Proof | null, call: string | undefined): HearProof | null {
  if (!proof || !isSpoken(proof)) return null;
  const { start_ms, end_ms } = proof;
  // The next call comes into the same window: the words of one call are never looked for in another one.
  if (proof.kind === "this_call") return call === undefined ? null : { kind: proof.kind, call, said_by: proof.said_by, start_ms, end_ms };
  return proof.playable ? { kind: proof.kind, recording_id: proof.recording_id, start_ms, end_ms, playable: true } : null;
}

/** Two proofs with the same words are two proofs, and so are the same words in two calls. */
const idOf = (proof: Proof, call: string | undefined) => `${proof.kind === "this_call" ? call : ""} ${proofId(proof)}`;

/** The core's answer. An error on the way there is no answer yet. */
const ready = (ask: HearProof): Promise<HearReady> => api.madadHearReady(ask).catch(() => ({ cannot: "later", levels: [] }));

/** Plays a proof and stops the one before. `onText`: it can only be read now, and where it stands open it says why. */
export async function hear(proof: Proof, call: string | undefined, onText: (proof: Proof) => void = () => {}): Promise<void> {
  // The one before ends at the press, not when this one is there.
  const stopped = stopHearing();
  const ask = askFor(proof, call);
  if (!ask) return onText(proof);
  const id = idOf(proof, call);
  const mine = (waited = { id });
  let [said] = await Promise.all([ready(ask), stopped]);
  if (mine !== waited) return;
  let { cannot } = said;
  if (!cannot) {
    change({ playing: { id, since: Date.now() } });
    cannot = await api.madadHear(ask).catch(() => "no_sound" as const);
    if (mine !== waited) return;
    change({ playing: null });
    // Another device since it was made ready: which one is asked about?
    if (cannot === "ask") {
      said = await ready(ask);
      if (mine !== waited) return;
      ({ cannot } = said);
    }
  }
  waited = null;
  if (cannot === "ask") wanted = id;
  if (cannot) {
    change({ answer: { id, ...said, cannot } });
    onText(proof);
  }
}

/** "Is this a headset?" is answered. What somebody wanted to hear plays now; nothing else does. */
async function answered(proof: Proof, call: string | undefined, device: string, headset: boolean): Promise<void> {
  const [ask, id, wants] = [askFor(proof, call), idOf(proof, call), wanted];
  try {
    await api.madadHeadset(device, headset);
  } catch {
    // It was not kept, so the question stays, and says so.
    if (hearing.answer?.id === id) change({ answer: { ...hearing.answer, unkept: true } });
    return;
  }
  if (!ask) return;
  change({ answer: { id, ...(await ready(ask)) } });
  // Not when it was closed meanwhile.
  if (headset && wants === id && wanted === id) await hear(proof, call);
}

export async function stopHearing(): Promise<void> {
  wanted = null;
  if (!waited) return;
  waited = null;
  change({ playing: null });
  await api.madadHearStop().catch(() => {});
}

/** What was closed is not heard any longer, and nothing of a call goes on into the next one or after its window. */
export function useStopWith(proof: Proof | null, call: string | undefined): void {
  const id = proof && idOf(proof, call);
  useEffect(() => () => { if (id && (waited?.id === id || wanted === id)) void stopHearing(); }, [id]);
  useEffect(() => () => void stopHearing(), [call]);
}

/** The sound of the open proof. Null: this app does not play yet, or the proof has no sound. */
export function useSound(proof: Proof | null, call: string | undefined): ProofSound | null {
  const { playing, answer } = useSyncExternalStore(watch, now);
  const [at, setAt] = useState(0);
  const ask = askFor(proof, call);
  const id = proof && ask ? idOf(proof, call) : null;

  useEffect(() => {
    if (!ask || !id) return;
    let [gone, timer] = [false, 0];
    const look = async () => {
      const said = await ready(ask);
      if (gone) return;
      const { answer } = hearing;
      change({ answer: { id, ...said, unkept: said.cannot === "ask" && answer?.id === id && answer.device === said.device && answer.unkept } });
      if (said.cannot && MAY_CHANGE.has(said.cannot)) timer = window.setTimeout(look, ASK_AGAIN_MS);
    };
    void look();
    return () => {
      gone = true;
      window.clearTimeout(timer);
    };
    // `ask` is made anew with every drawing of the same proof.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  const plays = id !== null && playing?.id === id;
  useEffect(() => {
    if (!plays) return;
    setAt(Date.now());
    const step = setInterval(() => setAt(Date.now()), STEP_MS);
    return () => clearInterval(step);
  }, [plays]);

  if (!proof || !id) return null;
  const said = answer?.id === id ? answer : null;
  if (said?.cannot === "off") return null;
  // A device that nobody can name is not asked about: then headphones are what is missing.
  const asks = said?.cannot === "ask" && said.device ? said.device : null;
  return {
    onPlay: () => void hear(proof, call),
    onStop: () => void stopHearing(),
    playing: plays ? Math.max(0, at - playing.since) : null,
    cannot: !said || said.cannot === "later" ? "coming" : said.cannot === "ask" ? "headphones" : said.cannot,
    ask: asks === null ? null : { device: asks, unkept: said?.unkept, onAnswer: (headset) => void answered(proof, call, asks, headset) },
    levels: said?.levels.length ? said.levels : undefined,
  };
}

/** The proofs on the page: old recordings among them are fetched before anybody presses. */
export function useAhead(proofs: readonly Proof[] | undefined): void {
  const [asked] = useState(() => new Set<string>());
  useEffect(() => {
    for (const proof of proofs ?? []) {
      const ask = askFor(proof, undefined);
      if (!ask || asked.has(proofId(proof))) continue;
      asked.add(proofId(proof));
      void ready(ask);
    }
  }, [proofs, asked]);
}

/** "Hear it again": the words of a finished line of this call, or of one fact in it. */
export function proofOfLine(line: StoredLine | undefined, fact_id?: string): SpokenProof | null {
  if (!line || line.gone || line.record.state === "moving") return null;
  const { id, side, lang = "", shown, facts, start_ms, end_ms } = line.record;
  const fact = facts.find((one) => one.id === fact_id);
  const [from, to] = fact?.sound ?? [start_ms, end_ms];
  return { kind: "this_call", line_id: id, ...(fact && { fact_id }), start_ms: from, end_ms: to, said_by: side, quote: shown.text, quote_lang: lang };
}
