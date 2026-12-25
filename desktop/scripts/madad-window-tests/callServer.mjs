// A call that goes on whether anybody listens or not, as a real one does. The player's own server (tools/madad-pretend-call,
// serve) gives each reader a run of its own, so for a reader who is away the call stands still, and nobody ever misses two
// minutes of it. Here there is one clock for everybody: the test says up to which moment the call goes and how fast, and can
// take the connection away. What a late reader gets is the player's own answer (section 8 of docs/MADAD_CONTRACT.md).
import { once } from "node:events";
import { createServer } from "node:http";
import { answer, readCall, Reader } from "../../../tools/madad-pretend-call/state.mjs";

/** The largest step a timer waits. */
const STEP_MS = 50;

/** `bytes`: a saved call. The call stands before its first message until `play`. */
export async function startCall(bytes) {
  const messages = readCall(bytes).map((message) => {
    const { type, at_ms } = JSON.parse(message.text);
    return { ...message, type, at_ms };
  });
  const end = messages.at(-1).at;
  /** What a reader who was there all the time knows: the truth the page is compared with. */
  const reader = new Reader();
  const open = new Set();
  /** Every answer the server gave: from which message on, and what it was. */
  const asked = [];
  let next = 0;
  let position = -1;
  let away = false;

  const event = ({ id, text }) => `${id === undefined ? "" : `id: ${id}\n`}data: ${text}\n\n`;

  function reach(at) {
    position = Math.max(position, at);
    for (; next < messages.length && messages[next].at <= position; next++) {
      const { seq, text } = messages[next];
      reader.take(JSON.parse(text));
      for (const response of open) response.write(event({ id: seq, text }));
    }
    if (next === messages.length) for (const response of open) response.end();
  }

  const server = createServer((request, response) => {
    if (away) return request.socket.destroy();
    const last = request.headers["last-event-id"];
    const wanted = last ? Number(last) + 1 : Number(new URL(request.url, "http://call").searchParams.get("from")) || undefined;
    // Over, and nothing is missing: 204 tells the browser not to ask again.
    if (next === messages.length && wanted > messages.at(-1).seq) return void response.writeHead(204, { "access-control-allow-origin": "*" }).end();
    response.writeHead(200, { "content-type": "text/event-stream; charset=utf-8", "cache-control": "no-store", "access-control-allow-origin": "*" });
    // Everything up to now, at once. The rest comes with the clock.
    const now = messages[Math.min(next, messages.length - 1)].seq;
    const rest = messages.length - Math.min(next, messages.length - 1);
    const all = answer(messages, { now, from: wanted });
    const missed = all.slice(0, all.length - rest);
    if (next === messages.length) missed.push(all.at(-1));
    asked.push({ from: wanted, gave: missed.some(({ text }) => text.includes('"type":"call.snapshot"')) ? "snapshot" : "messages", count: missed.length, parts: missed.filter(({ text }) => text.includes('"type":"call.snapshot"')).length });
    response.write(missed.map(event).join(""));
    if (next === messages.length) return void response.end();
    open.add(response);
    response.on("close", () => open.delete(response));
  });
  server.listen(0, "127.0.0.1");
  await once(server, "listening");

  return {
    url: `http://127.0.0.1:${server.address().port}/`,
    messages,
    end,
    asked,
    reader,
    /** The number of the newest message that was sent. */
    last: () => reader.last,
    position: () => position,
    /** So long the call has stood still so far: `at` counts on while it is paused, the recording's own clock does not. */
    stood: () => (next ? messages[next - 1].at - messages[next - 1].at_ms : 0),
    /** The call goes on to this moment, `speed` times as fast as it was said. */
    async play(to, speed = 1) {
      const [from, start, until] = [Math.max(position, 0), performance.now(), Math.min(to, end)];
      while (position < until) {
        reach(Math.min(until, from + (performance.now() - start) * speed));
        const due = Math.min(until, messages[next]?.at ?? until);
        const wait = (due - from) / speed - (performance.now() - start);
        if (position < until) await new Promise((done) => setTimeout(done, Math.min(STEP_MS, Math.max(0, wait))));
      }
    },
    /** The connection is gone for everybody, and nobody gets a new one. The call goes on. */
    cut() {
      away = true;
      server.closeAllConnections();
    },
    back() {
      away = false;
    },
    async close() {
      server.closeAllConnections();
      await new Promise((done) => server.close(done));
    },
  };
}
