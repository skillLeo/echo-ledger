// Captions for a REAL recording in the built "EchoLedger Test", without a speech company: the stand-in server of the long
// run (../soak-stand-in.mjs, --captions) answers the app's request for its live streams with an address on this machine,
// and there the pretend Soniox (tools/madad-pretend-engines) hears the recording's sound and says a sentence for every run
// of it. Each sentence has a number of its own, so whatever becomes of it on the way can be counted (lines.mjs).
//
// Nothing here is what anybody said, and no word is kept: only the numbers, the sides and the times. Plain Node, no packages.
import { appendFileSync } from "node:fs";
import { randomUUID } from "node:crypto";
import soniox from "../../../tools/madad-pretend-engines/engines/soniox-live.mjs";
import { openSocket } from "../../../tools/madad-pretend-engines/socket.mjs";

export const PATH = "/transcribe-websocket";
/** The numbers of the two sides are far apart, so a sentence on the wrong side is seen. */
export const FIRST = { me: 10_001, them: 20_001 };
/** A call is long before one side has said so many. */
const MOST = 9_000;
/** What the server calls the two sides, and what the call's record calls them. */
const SIDE = { me: "me", client: "them" };
/** The server's own streams last so long: then a new one takes over while the old one still runs. */
const STREAM_S = 900;
/**
 * Two streams of one side hear the same sound for a moment when one takes over, and that is one sentence. It is told by the sound
 * itself. A stream that began in the middle of it has another loudest place perhaps: then by the end, which comes in both within
 * this. The next run of the made-up call ends 320 ms later at the earliest, so it is never taken for the one before.
 */
const TOGETHER_MS = 150;
/** The made-up call repeats every minute: a sound from longer ago is another sentence. */
const REMEMBERED_MS = 10_000;

/** What tells one run of sound from another: the samples around its loudest one. */
export function soundOf(clip) {
  let [loudest, place] = [-1, 0];
  for (let i = 0; i + 1 < clip.length; i += 2) {
    const loud = Math.abs(clip.readInt16LE(i));
    if (loud > loudest) [loudest, place] = [loud, i];
  }
  return clip.subarray(Math.max(0, place - 64), place + 64).toString("base64");
}

/** The sentences of one side. Their numbers never come twice, and two streams that hear the same sound say the same one. */
export class Sentences {
  #next;
  #ended = [];
  constructor(side) {
    this.#next = FIRST[side];
  }
  /** The sentence that `stream` is in the middle of. */
  now() {
    return this.#next;
  }
  /** The sentence that ends for `stream` at `at`, and the `sound` it was ([`soundOf`]). */
  ends(stream, at, sound) {
    this.#ended = this.#ended.filter((one) => at - one.at < REMEMBERED_MS);
    // A stream that ended this one already is at the next: sound that comes in one piece after a pause ends many at once.
    const others = this.#ended.filter((one) => !one.streams.has(stream));
    const same = others.find((one) => one.sound === sound) ?? others.findLast((one) => one === this.#ended.at(-1) && at - one.at < TOGETHER_MS);
    if (same) {
      same.streams.add(stream);
      return same.number;
    }
    this.#ended.push({ streams: new Set([stream]), at, sound, number: this.#next });
    this.#next += 1;
    return this.#next - 1;
  }
}

/** Every number of a sentence that stands in a text. */
export const numbersIn = (text) => (String(text ?? "").match(/(?<!\d)\d{5}(?!\d)/g) ?? []).map(Number).filter((n) => Object.values(FIRST).some((first) => n >= first && n < first + MOST));

/**
 * What each side says. Both have the same sound here, the virtual sound card's, and the app takes the same words at the same
 * moment for an echo of the speakers and keeps them once. So the two sides have no words in common.
 */
export const SPEAKS = { me: (n) => `This is made up, sentence ${n} of the test.`, them: (n) => `Nobody ever told anyone number ${n}, it only sounds so.` };
/** The translations. */
const SAYS = { en: (n) => `This is made up, sentence ${n} of the test.`, ar: (n) => `هذا مجرد اختبار، الجملة ${n} من التجربة.`, ur: (n) => `یہ صرف امتحان ہے، جملہ ${n} یہاں ختم ہوتا ہے۔` };

/** What the server answers when the app asks for its streams: `sides` is `{me: "ar", client: null}`, the language each is translated into. */
export function grants(address, sides) {
  return {
    provider: "soniox",
    mode: "cloud",
    expires_at: new Date(Date.now() + 60_000).toISOString(),
    keyterms: [],
    grant_id: randomUUID().replaceAll("-", "").slice(0, 26),
    grants: Object.entries(sides).map(([channel, into]) => ({
      channel,
      transport: "websocket",
      protocol: "soniox_rt_header",
      ws_url: `ws://${address}${PATH}?side=${SIDE[channel]}`,
      redeem_by: new Date(Date.now() + 60_000).toISOString(),
      max_session_seconds: STREAM_S,
      audio: { encoding: "pcm_s16le", sample_rate: 16_000, channels: 1, frame_ms: 50 },
      api_key: `snx_temp_pretend-${randomUUID()}`,
      init_messages: [{
        model: "stt-rt-v6",
        audio_format: "pcm_s16le",
        sample_rate: 16_000,
        num_channels: 1,
        enable_endpoint_detection: true,
        max_endpoint_delay_ms: 500,
        enable_language_identification: true,
        language_hints: ["en"],
        ...(into && { translation: { type: "one_way", target_language: into } }),
      }],
    })),
  };
}

/**
 * The part of the server that belongs to the captions. `file` gets one JSON line for each thing that happened:
 * `{at, stream, side, opened}`, `{at, stream, side, said}`, `{at, stream, side, closed}` and at the end `{at, lines: [{side,
 * from, to, numbers}]}`, the lines of the call as the app sends them once it is over. `{at, asks, person}`: the app asked for its
 * streams, with the id of the person or project whose names they are to know (null: with nobody's).
 */
export function captions(file, now = Date.now) {
  const note = (entry) => appendFileSync(file, `${JSON.stringify({ at: now(), ...entry })}\n`);
  const sentences = { me: new Sentences("me"), them: new Sentences("them") };
  let streams = 0;

  /** The answer to a request of the app's, or null when it is none of this part's. */
  const answer = (method, path, body, host) => {
    const asked = () => JSON.parse(body.toString("utf8") || "{}");
    const known = (names) => names.filter((name) => SIDE[name]);
    if (method === "POST" && path === "stt/token") {
      const { channels = ["me", "client"], client_id: person = null } = asked();
      note({ asks: "captions", person });
      return [200, grants(host, Object.fromEntries(known(channels).map((name) => [name, null])))];
    }
    if (method === "POST" && /^madad\/calls\/[^/]+\/ear1$/.test(path)) {
      const { sides = {}, file_id: person = null } = asked();
      note({ asks: "translated captions", person });
      return [200, { ...grants(host, Object.fromEntries(known(Object.keys(sides)).map((name) => [name, sides[name].into ?? null]))), translate: "on" }];
    }
    // A person whom the server does not know is dropped again by the call window. Nothing is known about this one.
    const before = method === "GET" && path.match(/^madad\/projects\/([a-z0-9]+)\/before$/);
    if (before) {
      return [200, { file: { id: before[1], name: "Made up", kind: "client" }, where: null, where_guess: null, where_ask: false, read: { done: 0, of: 0 }, last_agreed: null, which: null, open: [], sentences: { state: "none", items: [] } }];
    }
    if (method === "POST" && path === "usage") return [201, {}];
    if (method === "POST" && /^sessions\/[^/]+\/transcripts$/.test(path)) return [201, {}];
    if (method === "PUT" && /^madad\/calls\/[^/]+\/lines$/.test(path)) {
      const { contract, lines } = asked();
      note({ lines: lines.map((line) => ({ side: line.side, from: line.start_ms, to: line.end_ms ?? null, numbers: numbersIn(line.shown?.text), translated: numbersIn(line.translation?.text) })) });
      return [201, { lines: lines.length, contract }];
    }
    return null;
  };

  /** A stream of the app's: the pretend Soniox hears it, and this part says which sentence it is. */
  const upgrade = (request, socket, head) => {
    socket.on("error", () => {});
    const { pathname, searchParams } = new URL(request.url ?? "/", "http://127.0.0.1");
    const side = searchParams.get("side");
    if (pathname !== PATH || !sentences[side]) return void socket.end("HTTP/1.1 404 Not Found\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
    const stream = (streams += 1);
    let heard = null;
    const line = openSocket(request, socket, head, {
      message(bytes, isText) {
        if (heard) return void (isText ? heard.text(bytes.toString("utf8")) : heard.sound(bytes));
        const text = isText ? bytes.toString("utf8") : "null";
        const asked = JSON.parse(text);
        if (asked?.type === "keepalive") return;
        const into = asked?.translation?.target_language;
        // A run that goes on comes as its loudness, one that is over as its sound.
        const pick = (clip) => {
          const over = Buffer.isBuffer(clip);
          const number = over ? sentences[side].ends(stream, now(), soundOf(clip)) : sentences[side].now();
          if (over && line.open) note({ stream, side, said: number });
          return { row: { text: SPEAKS[side](number), ...(into && { translated: (SAYS[into] ?? SAYS.en)(number) }) }, ms: over ? Math.round(clip.length / 32) : clip.ms };
        };
        const say = (message) => line.send(JSON.stringify(message));
        const end = (message) => { say(message); line.close(); };
        const wrong = soniox.unsigned(request, asked);
        if (wrong) return void end(wrong);
        heard = soniox.routes[`WS ${PATH}`]({ asked, say, end, pick });
        if (heard.refusal) return void end(heard.refusal);
        note({ stream, side, opened: true, into: into ?? null });
      },
      closed: () => note({ stream, side, closed: true })
    }, soniox.protocolOf(request));
    if (!line) socket.end("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
  };
  return { answer, upgrade };
}
