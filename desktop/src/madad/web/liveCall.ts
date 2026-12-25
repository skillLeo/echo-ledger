// The real call, from the relay (MC-13). The page asks the website for a ticket that can only read this one call, and reads
// the relay's event stream with it. The ticket goes in a header, so it stands in no address and in no list of visited pages:
// that is why this is a fetch and not an EventSource. Nothing about the call is sent, and nothing is written down here.
import { readMessage, type CallSource } from "./source";

export interface LiveCallPlace {
  /** The website's address that gives a ticket for this call. */
  ticket: string;
  /** The website's mark for a page it drew itself. */
  csrf: string;
}

/** Tries again after so long, each time longer while nothing comes. */
export const AGAIN_MS = { first: 3_000, most: 30_000 } as const;
/** The next ticket is asked for so long before the end of this one. */
export const EARLY_MS = 2 * 60_000;
/** The relay says something at least every 15 s. After so long without a byte the line is cut, whatever the browser thinks. */
export const SILENT_MS = 45_000;

interface Ticket {
  url: string;
  token: string;
  /** By this page's own clock, which may be wrong by hours: so it is counted from how long the ticket lasts. */
  until: number;
}

type Refusal = "refused" | "over" | { again: number };

/** What an answer that is no stream and no ticket means. */
function meaning(answer: Response): Refusal {
  if (answer.status === 409) return "over";
  if ([401, 403, 404, 419].includes(answer.status)) return "refused";
  const seconds = Number(answer.headers.get("Retry-After"));
  return { again: Number.isFinite(seconds) && seconds > 0 ? Math.min(seconds * 1_000, AGAIN_MS.most) : 0 };
}

/** The relay says why it lets this page go: other pages of the same call took its place. */
function isReplaced(end: string): boolean {
  try {
    return (JSON.parse(end) as { code?: unknown } | null)?.code === "replaced";
  } catch {
    return false;
  }
}

interface StreamEvent {
  /** Empty for a message of the call. */
  name: string;
  data: string;
}

/** Each event in a stream of bytes, as it comes. A letter may be cut in two between two parts. */
export async function* eventsOf(body: ReadableStream<Uint8Array>, heard: () => void): AsyncGenerator<StreamEvent> {
  const reader = body.getReader();
  const text = new TextDecoder();
  let rest = "";
  let data: string[] = [];
  let name = "";
  try {
    for (;;) {
      const { done, value } = await reader.read();
      if (done) return;
      heard();
      const lines = (rest + text.decode(value, { stream: true })).split("\n");
      rest = lines.pop() ?? "";
      for (const one of lines) {
        const line = one.endsWith("\r") ? one.slice(0, -1) : one;
        if (line.startsWith("data:")) data.push(line.slice(line[5] === " " ? 6 : 5));
        else if (line.startsWith("event:")) name = line.slice(6).trim();
        else if (line === "") {
          if (data.length > 0) yield { name, data: data.join("\n") };
          data = [];
          name = "";
        }
      }
    }
  } finally {
    // Also when the listener stopped in the middle: the line is closed then.
    reader.cancel().catch(() => undefined);
  }
}

export function liveCall({ ticket: address, csrf }: LiveCallPlace): CallSource {
  // Kept between two openings: the page opens again for each message it misses, and needs no new ticket for that.
  let kept: Ticket | undefined;

  async function ticket(signal: AbortSignal): Promise<Ticket | Refusal> {
    if (kept && Date.now() < kept.until - EARLY_MS) return kept;
    const answer = await fetch(address, { method: "POST", headers: { Accept: "application/json", "X-CSRF-TOKEN": csrf }, credentials: "same-origin", cache: "no-store", redirect: "error", signal });
    if (!answer.ok) return meaning(answer);
    const { url, token, expires_at } = (await answer.json()) as { url: string; token: string; expires_at: string };
    const theirs = Date.parse(answer.headers.get("Date") ?? "") || Date.now();
    return (kept = { url, token, until: Date.now() + Date.parse(expires_at) - theirs });
  }

  return {
    open(from, listener) {
      const stopped = new AbortController();
      let next = from;
      /** Only some parts of the whole call came. They all carry the same number, so what is missing has none to ask for. */
      let half = false;
      let ended = false;
      let wait: number = AGAIN_MS.first;
      let refusedOne = false;

      function take(data: string) {
        const message = readMessage(data);
        if (!message) return;
        wait = AGAIN_MS.first;
        half = message.type === "call.snapshot" && !message.data.last;
        next = half ? undefined : message.seq + 1;
        const state = message.type === "call.state" ? message.data : message.type === "call.snapshot" ? message.data.call : undefined;
        if (state) ended = state.state === "ended";
        listener.message(message);
      }

      /** One ticket and one stream, from its opening to its end. `now`: the next one follows at once, nobody has to know. */
      async function once(): Promise<Refusal | "now"> {
        const line = new AbortController();
        const close = () => line.abort();
        stopped.signal.addEventListener("abort", close);
        let silent = setTimeout(close, SILENT_MS);
        let early: ReturnType<typeof setTimeout> | undefined;
        let renew = false;
        const heard = () => {
          clearTimeout(silent);
          silent = setTimeout(close, SILENT_MS);
        };
        try {
          const mine = await ticket(line.signal);
          if (typeof mine === "string" || "again" in mine) return mine;
          const url = new URL(mine.url);
          if (next !== undefined) url.searchParams.set("from", String(next));
          const answer = await fetch(url, { headers: { Accept: "text/event-stream", Authorization: `Bearer ${mine.token}` }, credentials: "omit", cache: "no-store", redirect: "error", referrerPolicy: "no-referrer", signal: line.signal });
          // A ticket can be too old for the relay's clock: another one is tried, once.
          if (answer.status === 401 && !refusedOne) {
            refusedOne = true;
            kept = undefined;
            return "now";
          }
          // The relay does not have the call at this moment: the app is not there yet, or its own line is cut. Whether the
          // call is over is the website's to say, so the next try asks it.
          if (answer.status === 404) {
            kept = undefined;
            return { again: 0 };
          }
          if (!answer.ok || !answer.body) return meaning(answer);
          refusedOne = false;
          early = setTimeout(() => {
            renew = true;
            close();
          }, Math.max(AGAIN_MS.most, mine.until - EARLY_MS - Date.now()));
          listener.found();
          for await (const { name, data } of eventsOf(answer.body, heard)) {
            if (stopped.signal.aborted) break;
            if (name === "") take(data);
            // Coming back would push out another page, which comes back too: they would go on like that for the whole call.
            else if (name === "end" && isReplaced(data)) return "refused";
          }
        } catch {
          // What went wrong is said nowhere: the text of an error can hold an address or a part of an answer.
          if (renew) return "now";
        } finally {
          clearTimeout(early);
          clearTimeout(silent);
          stopped.signal.removeEventListener("abort", close);
        }
        return ended && !half ? "over" : { again: 0 };
      }

      async function follow() {
        while (!stopped.signal.aborted) {
          const how = await once();
          if (stopped.signal.aborted) return;
          if (how === "now") continue;
          if (how === "over") return listener.over();
          if (how === "refused") {
            kept = undefined;
            return listener.refused();
          }
          listener.lost();
          await pause(Math.max(how.again, wait), stopped.signal);
          wait = Math.min(wait * 2, AGAIN_MS.most);
        }
      }
      void follow();
      return () => stopped.abort();
    },
  };
}

const pause = (ms: number, stop: AbortSignal) =>
  new Promise<void>((done) => {
    const timer = setTimeout(done, ms);
    stop.addEventListener("abort", () => {
      clearTimeout(timer);
      done();
    }, { once: true });
  });
