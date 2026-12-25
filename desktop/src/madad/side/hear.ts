// "Hear it": the page asks, the core plays into the headphones (src-tauri/src/madad/hear.rs). The page itself never plays, and it tells
// the core only where the words were said, never the words.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { api, type HearCannot, type HearProof, type HearReady } from "../../lib/ipc";
import type { Proof } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import type { ProofSound } from "./ProofPanel";
import { isSpoken, proofId, type SpokenProof } from "./proofs";

/** An open proof that cannot be heard is asked for again this often: headphones are put on, the connection comes back. */
export const ASK_AGAIN_MS = 3000;
const STEP_MS = 100;
/** With these, asking again can help. */
const MAY_CHANGE = new Set<HearCannot>(["headphones", "computer", "later"]);

/** What the core is asked. Null: nobody said it aloud, or the server has no sound of it. */
function askFor(proof: Proof | null): HearProof | null {
  if (!proof || !isSpoken(proof)) return null;
  const { start_ms, end_ms } = proof;
  if (proof.kind === "this_call") return { kind: proof.kind, said_by: proof.said_by, start_ms, end_ms };
  return proof.playable ? { kind: proof.kind, recording_id: proof.recording_id, start_ms, end_ms, playable: true } : null;
}

/** The core's answer. An error of the way there is no answer yet. */
const ready = (ask: HearProof): Promise<HearReady> => api.madadHearReady(ask).catch(() => ({ cannot: "later", levels: [] }));

export interface HearOf {
  /** The proof that stands open. */
  open: Proof | null;
  /** The proofs of the cards on the page: old recordings among them are fetched before anybody presses. */
  ahead?: readonly Proof[];
  /** This one can only be read now: it is opened, and says why. */
  onText: (proof: Proof) => void;
}
export interface Hear {
  /** For the open proof. Null: this app does not play yet, or the proof has no sound. */
  sound: ProofSound | null;
  /** Plays it, and stops the one before. */
  hear: (proof: Proof) => void;
}

export function useHear({ open, ahead = [], onText }: HearOf): Hear {
  const [answer, setAnswer] = useState<{ id: string } & HearReady | null>(null);
  const [playing, setPlaying] = useState<{ id: string; since: number } | null>(null);
  const [now, setNow] = useState(0);
  const text = useRef(onText);
  text.current = onText;
  /** Counts the presses: only the last one is still waited for. */
  const press = useRef(0);

  const ask = useMemo(() => askFor(open), [open]);
  const id = open && ask ? proofId(open) : null;
  useEffect(() => {
    if (!ask || !id) return;
    let [gone, timer] = [false, 0];
    const look = async () => {
      const said = await ready(ask);
      if (gone) return;
      setAnswer({ id, ...said });
      if (said.cannot && MAY_CHANGE.has(said.cannot)) timer = window.setTimeout(look, ASK_AGAIN_MS);
    };
    void look();
    return () => { gone = true; window.clearTimeout(timer); };
    // `ask` is made anew with every drawing of the same proof.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  const fetched = useRef(new Set<string>());
  useEffect(() => {
    for (const proof of ahead) {
      const early = askFor(proof);
      if (!early || early.kind === "this_call" || fetched.current.has(proofId(proof))) continue;
      fetched.current.add(proofId(proof));
      void ready(early);
    }
  }, [ahead]);

  const stop = useCallback(() => {
    press.current += 1;
    setPlaying(null);
    void api.madadHearStop().catch(() => {});
  }, []);
  const hear = useCallback(async (proof: Proof) => {
    const [mine, wanted, of] = [++press.current, askFor(proof), proofId(proof)];
    if (!wanted) return text.current(proof);
    setPlaying(null);
    const before = await ready(wanted);
    if (mine !== press.current) return;
    let { cannot } = before;
    if (!cannot) {
      setPlaying({ id: of, since: Date.now() });
      setNow(Date.now());
      cannot = await api.madadHear(wanted).catch(() => "no_sound" as const);
      if (mine !== press.current) return;
      setPlaying(null);
    }
    if (cannot) {
      setAnswer({ id: of, ...before, cannot });
      text.current(proof);
    }
  }, []);

  useEffect(() => {
    if (!playing) return;
    const step = setInterval(() => setNow(Date.now()), STEP_MS);
    return () => clearInterval(step);
  }, [playing]);
  // The core stops it too when the window goes; this is for a page that goes on without it.
  const plays = useRef(false);
  plays.current = playing !== null;
  useEffect(() => () => { if (plays.current) stop(); }, [stop]);

  if (!open || !id) return { sound: null, hear };
  const said = answer?.id === id ? answer : null;
  if (said?.cannot === "off") return { sound: null, hear };
  return {
    hear,
    sound: {
      onPlay: () => void hear(open),
      onStop: stop,
      playing: playing?.id === id ? Math.max(0, now - playing.since) : null,
      cannot: !said || said.cannot === "later" ? "coming" : said.cannot,
      levels: said?.levels.length ? said.levels : undefined,
    },
  };
}

/** "Hear it again": the words of a finished line of this call, or of one fact in it. */
export function proofOfLine(line: StoredLine | undefined, fact_id?: string): SpokenProof | null {
  if (!line || line.gone || line.record.state === "moving") return null;
  const { id, side, lang = "", shown, facts, start_ms, end_ms } = line.record;
  const fact = facts.find((one) => one.id === fact_id);
  const [from, to] = fact?.sound ?? [start_ms, end_ms];
  return { kind: "this_call", line_id: id, ...(fact && { fact_id }), start_ms: from, end_ms: to, said_by: side, quote: shown.text, quote_lang: lang };
}
