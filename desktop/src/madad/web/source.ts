// Where the page's messages come from. The page knows only this interface, never which source it has: today the pretend
// call (tools/madad-pretend-call), later a real call. A source only gives; there is no way to send anything through it.
import type { CallEvent } from "../store/events";

export interface CallListener {
  message(message: CallEvent): void;
  /** The connection is there, for the first time or again. */
  found(): void;
  /** The connection is gone. The source tries again by itself. */
  lost(): void;
  /** The call is over and nothing more comes. */
  over(): void;
  /** This page may not see the call, or not any more. Nothing more comes. */
  refused(): void;
}

export interface CallSource {
  /** Listens from message number `from` on, or to the whole call so far. Gives back how to stop; after that the
   *  listener hears nothing more. */
  open(from: number | undefined, listener: CallListener): () => void;
}

/** A message, or nothing when it is not one. What a parser says about a broken text can hold words of the call, so it
 *  never gets out of here. */
export function readMessage(text: unknown): CallEvent | undefined {
  if (typeof text !== "string") return undefined;
  try {
    const { v, seq, type, call, data } = JSON.parse(text) as Partial<CallEvent>;
    if (v !== 1 || !Number.isSafeInteger(seq) || typeof type !== "string" || typeof call !== "string" || typeof data !== "object" || data === null) return undefined;
    return JSON.parse(text) as CallEvent;
  } catch {
    return undefined;
  }
}

/** How long a stream that the server closed is left before it is asked for again. */
const AGAIN_MS = 3_000;

/** The pretend call's event stream. A browser that loses it asks by itself for what comes after the last number it got.
 *  When the server closes it for good, the call is over only if it said so itself; otherwise it is asked again. */
export function pretendCall(address: string): CallSource {
  return {
    open(from, listener) {
      let stream: EventSource | undefined;
      let again: ReturnType<typeof setTimeout> | undefined;
      let last: number | undefined;
      let ended = false;
      const start = (next: number | undefined) => {
        const url = new URL(address);
        if (next !== undefined) url.searchParams.set("from", String(next));
        stream = new EventSource(url);
        stream.onopen = () => listener.found();
        stream.onmessage = ({ data }) => {
          const message = readMessage(data);
          if (!message) return;
          last = message.seq;
          const state = message.type === "call.state" ? message.data : message.type === "call.snapshot" ? message.data.call : undefined;
          if (state) ended = state.state === "ended";
          listener.message(message);
        };
        stream.onerror = () => {
          if (ended) return listener.over();
          listener.lost();
          if (stream?.readyState === EventSource.CLOSED) again = setTimeout(() => start(last === undefined ? next : last + 1), AGAIN_MS);
        };
      };
      start(from);
      return () => {
        clearTimeout(again);
        if (!stream) return;
        stream.onopen = stream.onmessage = stream.onerror = null;
        stream.close();
      };
    },
  };
}
