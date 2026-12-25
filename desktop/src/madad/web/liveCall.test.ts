import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AGAIN_MS, EARLY_MS, liveCall, SILENT_MS } from "./liveCall";
import type { CallEvent } from "../store/events";

const PLACE = { ticket: "/madad/calls/c1/ticket", csrf: "page-mark" };
const RELAY = "https://relay.example.com/v1/call/view";
const LASTS_MS = 15 * 60_000;
const START = Date.parse("2026-12-25T12:00:00Z");
const bytes = new TextEncoder();

interface Asked {
  url: string;
  init: RequestInit & { headers: Record<string, string> };
}

/** The website and the relay in the test's hand. What is not told otherwise goes well. */
function outside() {
  const tickets: Asked[] = [];
  const streams: (Asked & { say(text: string | Uint8Array): void; end(): void; cut(): void })[] = [];
  const answers = { ticket: [] as (() => Response)[], stream: [] as (() => Response)[] };
  vi.stubGlobal("fetch", async (address: string | URL, init: Asked["init"]) => {
    const url = String(address);
    if (init.signal?.aborted) throw new DOMException("stopped", "AbortError");
    if (!url.startsWith("https://")) {
      tickets.push({ url, init });
      return (answers.ticket.shift() ?? (() => Response.json({ url: RELAY, token: `ticket-${tickets.length}`, expires_at: new Date(Date.now() + LASTS_MS).toISOString() }, { headers: { Date: new Date().toUTCString() } })))();
    }
    let hand!: ReadableStreamDefaultController<Uint8Array>;
    const body = new ReadableStream<Uint8Array>({ start: (one) => void (hand = one) });
    init.signal?.addEventListener("abort", () => {
      try {
        hand.error(new DOMException("stopped", "AbortError"));
      } catch {
        // It had ended by itself.
      }
    });
    streams.push({ url, init, say: (text) => hand.enqueue(typeof text === "string" ? bytes.encode(text) : text), end: () => hand.close(), cut: () => hand.error(new TypeError("network")) });
    return (answers.stream.shift() ?? (() => new Response(body, { headers: { "Content-Type": "text/event-stream" } })))();
  });
  return { tickets, streams, answers };
}

function listening(from?: number) {
  const heard: (string | number)[] = [];
  const stop = liveCall(PLACE).open(from, {
    message: ({ seq }) => heard.push(seq),
    found: () => heard.push("found"),
    lost: () => heard.push("lost"),
    over: () => heard.push("over"),
    refused: () => heard.push("refused"),
  });
  return { heard, stop };
}

const message = (seq: number, type = "line.partial", data: object = {}) => ({ v: 1, seq, at_ms: seq, call: "c1", type, data }) as unknown as CallEvent;
const event = (seq: number, type?: string, data?: object) => `data: ${JSON.stringify(message(seq, type, data))}\n\n`;
const pass = (ms = 0) => vi.advanceTimersByTimeAsync(ms);

beforeEach(() => void vi.useFakeTimers({ now: START }));
afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe("what goes out", () => {
  it("asks the website for a ticket with the page's own mark, and shows it to the relay in a header, never in an address", async () => {
    const { tickets, streams } = outside();
    listening(7);
    await pass();
    expect(tickets).toMatchObject([{ url: PLACE.ticket, init: { method: "POST", credentials: "same-origin", cache: "no-store", headers: { "X-CSRF-TOKEN": "page-mark" } } }]);
    expect(streams).toMatchObject([{ url: `${RELAY}?from=7`, init: { credentials: "omit", cache: "no-store", referrerPolicy: "no-referrer", headers: { Authorization: "Bearer ticket-1" } } }]);
    // It only reads: nothing is sent along, to neither of them.
    expect([...tickets, ...streams].map(({ init }) => init.body)).toEqual([undefined, undefined]);
    expect(streams[0].init.method ?? "GET").toBe("GET");
  });

  it("asks for the whole call when it has nothing yet", async () => {
    const { streams } = outside();
    listening();
    await pass();
    expect(streams[0].url).toBe(RELAY);
  });
});

describe("what comes in", () => {
  it("gives each message once and in order, also when a letter or a line is cut between two parts", async () => {
    const { streams } = outside();
    const said: unknown[] = [];
    liveCall(PLACE).open(undefined, { message: ({ data }) => said.push(data), found: vi.fn(), lost: vi.fn(), over: vi.fn(), refused: vi.fn() });
    await pass();
    const all = bytes.encode(`: hello\r\n\r\nid: 1\r\ndata: ${JSON.stringify(message(1, "line.partial", { text: "السعر ٤٥٠٠ ریال" }))}\r\n\r\n: \n\n${event(2, "line.partial", { text: "ٹھیک ہے" })}`);
    for (const one of all) streams[0].say(Uint8Array.of(one));
    await pass();
    expect(said).toEqual([{ text: "السعر ٤٥٠٠ ریال" }, { text: "ٹھیک ہے" }]);
  });

  it("leaves out what is no message, and says nothing of it anywhere", async () => {
    const says = (["log", "info", "warn", "error", "debug"] as const).map((name) => vi.spyOn(console, name));
    const { streams } = outside();
    const { heard } = listening();
    await pass();
    streams[0].say(`data: {"v":1,"text":"SECRET\n\n${event(4)}`);
    await pass();
    expect(heard).toEqual(["found", 4]);
    streams[0].cut();
    await pass();
    says.forEach((say) => expect(say).not.toHaveBeenCalled());
  });
});

describe("a line that is cut", () => {
  it("goes on from the next number with the same ticket, and waits longer each time", async () => {
    const { tickets, streams, answers } = outside();
    const { heard } = listening();
    await pass();
    streams[0].say(event(1) + event(2));
    await pass();
    streams[0].cut();
    await pass(AGAIN_MS.first - 1);
    expect(streams).toHaveLength(1);
    await pass(1);
    expect(streams[1].url).toBe(`${RELAY}?from=3`);
    expect(tickets).toHaveLength(1);
    expect(heard).toEqual(["found", 1, 2, "lost", "found"]);

    const down = () => new Response(null, { status: 503 });
    answers.stream.push(...Array.from({ length: 6 }, () => down));
    streams[1].end();
    const waits: number[] = [];
    for (let i = 0; i < 6; i++) {
      const before = Date.now();
      const count = streams.length;
      while (streams.length === count) await pass(500);
      waits.push(Date.now() - before);
    }
    expect(waits).toEqual([6_000, 12_000, 24_000, 30_000, 30_000, 30_000]);
  });

  it("asks for the whole call again when only some parts of it came: they all carry one number", async () => {
    const { streams } = outside();
    const { heard } = listening(5);
    await pass();
    streams[0].say(event(90, "call.snapshot", { part: 1, last: false, call: { state: "ended" }, lines: [] }));
    await pass();
    streams[0].end();
    await pass(AGAIN_MS.first);
    // The call has ended, but the page does not have all of it yet.
    expect(heard).toEqual(["found", 90, "lost", "found"]);
    expect(streams[1].url).toBe(RELAY);
    streams[1].say(event(90, "call.snapshot", { part: 1, last: false, call: { state: "ended" }, lines: [] }) + event(90, "call.snapshot", { part: 2, last: true, older: 0, lines: [] }));
    streams[1].end();
    await pass();
    expect(heard.slice(4)).toEqual([90, 90, "over"]);
  });

  it("is noticed by its silence; a word that says nothing keeps it", async () => {
    const { streams } = outside();
    const { heard } = listening();
    await pass();
    for (let i = 0; i < 6; i++) {
      await pass(SILENT_MS - 1_000);
      streams[0].say(": \n\n");
    }
    await pass(SILENT_MS - 1_000);
    expect(heard).toEqual(["found"]);
    await pass(1_000);
    expect(heard).toEqual(["found", "lost"]);
    expect(streams[0].init.signal?.aborted).toBe(true);
  });
});

describe("the end", () => {
  it("is what the call says, not that the line ended", async () => {
    const { streams } = outside();
    const { heard } = listening();
    await pass();
    streams[0].say(event(8, "call.state", { state: "ended" }));
    streams[0].end();
    await pass(AGAIN_MS.most * 2);
    expect(heard).toEqual(["found", 8, "over"]);
    expect(streams).toHaveLength(1);
  });

  it("is told by the website when the relay has no such call any more", async () => {
    const { tickets, streams, answers } = outside();
    const { heard } = listening();
    answers.stream.push(() => new Response(null, { status: 404 }));
    await pass();
    expect(heard).toEqual(["lost"]);
    answers.ticket.push(() => Response.json({ code: "session_not_recording" }, { status: 409 }));
    await pass(AGAIN_MS.first);
    expect(heard).toEqual(["lost", "over"]);
    expect([tickets.length, streams.length]).toEqual([2, 1]);
  });

  it("is for good when the page may not see the call", async () => {
    for (const status of [401, 403, 404, 419]) {
      const { tickets, streams, answers } = outside();
      answers.ticket.push(() => Response.json({}, { status }));
      const { heard } = listening();
      await pass(AGAIN_MS.most * 2);
      expect([status, heard, tickets.length, streams.length]).toEqual([status, ["refused"], 1, 0]);
    }
  });

  it("is for good when other pages of this call took its place: coming back would only push out the next one", async () => {
    const { tickets, streams } = outside();
    const { heard } = listening();
    await pass();
    streams[0].say(`${event(1)}event: end\ndata: {"code":"replaced"}\n\n`);
    streams[0].end();
    await pass(10 * 60_000);
    expect(heard).toEqual(["found", 1, "refused"]);
    expect([tickets.length, streams.length]).toEqual([1, 1]);
  });

  it("is a cut like any other for every other reason, also one that nobody here knows", async () => {
    const { streams } = outside();
    const { heard } = listening();
    for (const [at, code] of ['{"code":"ticket_over"}', '{"code":"later"}', "no json", "{}", "null"].entries()) {
      await pass(AGAIN_MS.most);
      streams[at].say(`event: end\ndata: ${code}\n\n`);
      streams[at].end();
    }
    await pass(AGAIN_MS.most);
    expect(streams).toHaveLength(6);
    expect(heard.filter((one) => one !== "found")).toEqual(Array(5).fill("lost"));
  });

  it("does not come from one old ticket: another one is tried, once", async () => {
    const { tickets, streams, answers } = outside();
    const old = () => new Response(null, { status: 401 });
    answers.stream.push(old);
    const { heard } = listening();
    await pass();
    expect(heard).toEqual(["found"]);
    expect(streams[1].init.headers.Authorization).toBe("Bearer ticket-2");
    answers.stream.push(old, old);
    streams[1].cut();
    await pass(AGAIN_MS.first);
    expect(heard).toEqual(["found", "lost", "refused"]);
    expect(tickets).toHaveLength(3);
  });
});

it("waits as long as it is told to, and tries again when the website cannot be reached", async () => {
  const { tickets, answers } = outside();
  answers.ticket.push(() => Response.json({}, { status: 429, headers: { "Retry-After": "20" } }), () => {
    throw new TypeError("no network");
  });
  const { heard } = listening();
  await pass(19_999);
  expect(tickets).toHaveLength(1);
  await pass(1);
  expect(tickets).toHaveLength(2);
  await pass(AGAIN_MS.first * 2);
  expect(heard).toEqual(["lost", "lost", "found"]);
});

it("changes to a new ticket two minutes before the end of the old one, and nobody has to know", async () => {
  const { tickets, streams } = outside();
  const { heard } = listening();
  await pass();
  const keep = setInterval(() => streams.at(-1)?.say(": \n\n"), 15_000);
  streams[0].say(event(1));
  await pass(LASTS_MS - EARLY_MS - 1_000);
  expect(tickets).toHaveLength(1);
  await pass(1_000);
  expect(tickets).toHaveLength(2);
  expect(streams).toHaveLength(2);
  expect(streams[0].init.signal?.aborted).toBe(true);
  expect(streams[1]).toMatchObject({ url: `${RELAY}?from=2`, init: { headers: { Authorization: "Bearer ticket-2" } } });
  expect(heard).toEqual(["found", 1, "found"]);
  clearInterval(keep);
});

it("counts a ticket's time also on a computer whose clock is hours wrong", async () => {
  const { tickets, streams, answers } = outside();
  const theirs = START - 5 * 3_600_000;
  answers.ticket.push(() => Response.json({ url: RELAY, token: "t", expires_at: new Date(theirs + LASTS_MS).toISOString() }, { headers: { Date: new Date(theirs).toUTCString() } }));
  listening();
  await pass();
  streams[0].cut();
  await pass(AGAIN_MS.first);
  expect([tickets.length, streams.length]).toEqual([1, 2]);
});

it("closes the line when the page goes, and nothing is heard or asked after that", async () => {
  const { tickets, streams } = outside();
  const { heard, stop } = listening();
  await pass();
  stop();
  await pass(AGAIN_MS.most * 4);
  expect(streams[0].init.signal?.aborted).toBe(true);
  expect(heard).toEqual(["found"]);
  expect([tickets.length, streams.length]).toEqual([1, 1]);
});
