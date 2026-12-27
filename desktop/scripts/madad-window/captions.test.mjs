// The captions of the stand-in server, without the app: the server runs as the long run starts it, and this test is the app.
import assert from "node:assert/strict";
import { execFileSync, spawn } from "node:child_process";
import { existsSync, mkdtempSync, readFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { after, test } from "node:test";
import { fileURLToPath } from "node:url";
import { FIRST, numbersIn, Sentences, soundOf, SPEAKS } from "./captions.mjs";
import { read, wrongIn } from "./lines.mjs";

const scripts = fileURLToPath(new URL("..", import.meta.url));
const folder = mkdtempSync(join(tmpdir(), "madad-captions-"));
const TOKEN = "made-up-token-of-this-test-0123456789";
const running = [];
after(() => {
  for (const one of running) one.kill();
  rmSync(folder, { recursive: true, force: true });
});
const until = async (what, ms = 15_000) => {
  for (const end = Date.now() + ms; Date.now() < end; await new Promise((go) => setTimeout(go, 20))) {
    const is = what();
    if (is) return is;
  }
  throw new Error(`waited ${ms} ms in vain: ${what}`);
};

async function server(name, ...more) {
  const ready = join(folder, `${name}-ready.json`);
  running.push(spawn(process.execPath, [join(scripts, "soak-stand-in.mjs"), "--log", join(folder, `${name}.jsonl`), "--ready", ready, "--files", join(folder, name), "--summary", join(folder, `${name}-uploads.jsonl`), ...more], { env: { ...process.env, SOAK_TOKEN: TOKEN }, stdio: "ignore" }));
  const { port } = await until(() => existsSync(ready) && readFileSync(ready, "utf8").endsWith("}") && JSON.parse(readFileSync(ready, "utf8")));
  const ask = async (method, path, body, token = TOKEN) => {
    const answer = await fetch(`http://127.0.0.1:${port}/api/${path}`, { method, headers: { Authorization: `Bearer ${token}` }, body: JSON.stringify(body) });
    return [answer.status, await answer.json()];
  };
  return { port, ask };
}

/** The first `seconds` of the long run's own sound, 16 kHz mono, in pieces of 50 ms. */
const wav = join(folder, "call.wav");
execFileSync(process.execPath, [join(scripts, "soak-audio.mjs"), wav]);
function sound(seconds) {
  const bytes = readFileSync(wav).subarray(44, 44 + 96_000 * seconds);
  const out = Buffer.alloc(Math.floor(bytes.length / 6) * 2);
  for (let i = 0; i < out.length / 2; i += 1) out.writeInt16LE(bytes.readInt16LE(i * 6), i * 2);
  return Array.from({ length: Math.floor(out.length / 1600) }, (_, i) => out.subarray(i * 1600, (i + 1) * 1600));
}

/** A stream as the app opens one. The key goes with the connection, in the way a program without own headers can send it. */
async function stream(grant) {
  const socket = new WebSocket(grant.ws_url, ["soniox-api-key", grant.api_key]);
  const messages = [];
  socket.onmessage = ({ data }) => messages.push(JSON.parse(data));
  await new Promise((open, failed) => { socket.onopen = open; socket.onerror = failed; });
  for (const frame of grant.init_messages) socket.send(JSON.stringify(frame));
  // Without a translation no token says which of the two it is.
  const tokens = (status) => messages.flatMap((one) => one.tokens ?? []).filter((one) => one.is_final && (one.translation_status ?? "original") === status && !/^<\w+>$/.test(one.text)).map((one) => one.text).join("");
  return { socket, messages, tokens, end: async () => { socket.send(""); await until(() => messages.some((one) => one.finished)); } };
}

test("who the call is with is noted for each request, and nobody when the app names nobody", async () => {
  const file = join(folder, "person-captions.jsonl");
  const { ask } = await server("person", "--captions", file);
  await ask("POST", "madad/calls/01abc/ear1", { sides: { me: { language: null, into: "ur" } }, file_id: "one" });
  await ask("POST", "stt/token", { channels: ["me"], client_id: "two" });
  await ask("POST", "stt/token", { channels: ["me"] });
  const [status, before] = await ask("GET", "madad/projects/one/before");
  assert.deepEqual([status, before.file.id, before.read, before.open], [200, "one", { done: 0, of: 0 }, []], "a person whom the server knows, and nothing more");
  const asks = read(readFileSync(file, "utf8")).filter((one) => one.asks).map(({ asks: what, person }) => [what, person]);
  assert.deepEqual(asks, [["translated captions", "one"], ["captions", "two"], ["captions", null]]);
});

test("each run of sound is a sentence with a number of its own, translated when the app asks for it", async () => {
  const file = join(folder, "one-captions.jsonl");
  const { ask } = await server("one", "--captions", file);
  assert.equal((await ask("POST", "stt/token", {}, "somebody-else"))[0], 401);
  const [status, answer] = await ask("POST", "madad/calls/01abc/ear1", { sides: { me: { language: "ur", into: "ar" }, client: { language: null, into: "ur" } }, sample_rate: 16000, reports_all: true });
  assert.equal(status, 200);
  assert.equal(answer.translate, "on");
  assert.deepEqual(answer.grants.map((one) => [one.channel, one.protocol, one.init_messages[0].translation.target_language]), [["me", "soniox_rt_header", "ar"], ["client", "soniox_rt_header", "ur"]]);
  assert.ok(answer.grants.every((one) => !JSON.stringify(one.init_messages).includes(one.api_key)), "a key stands in no message");

  const streams = await Promise.all(answer.grants.map(stream));
  for (const piece of sound(40)) for (const one of streams) one.socket.send(piece);
  for (const one of streams) await one.end();
  const events = () => read(readFileSync(file, "utf8"));
  const said = (side) => events().filter((one) => one.said && one.side === side).map((one) => one.said);
  for (const [i, side] of ["me", "them"].entries()) {
    const heard = numbersIn(streams[i].tokens("original"));
    assert.ok(heard.length >= 5, `${heard.length} sentences in 40 s`);
    assert.deepEqual(heard, heard.map((_, n) => FIRST[side] + n), "one after the other");
    assert.deepEqual(numbersIn(streams[i].tokens("translation")), heard, "every one is translated");
    assert.deepEqual(said(side), heard, "what was said is noted");
  }
  assert.doesNotMatch(readFileSync(file, "utf8"), /made up|Nobody|اختبار|امتحان/, "no word of it is kept");

  // The lines as the app sends them after the call, and what the judge says to them.
  const lines = streams.flatMap((one, i) => numbersIn(one.tokens("original")).map((number, n) => ({ id: `${i}-${n}`, side: ["me", "them"][i], start_ms: n * 5000, end_ms: n * 5000 + 4000, shown: { text: `sentence ${number}` } })));
  const now = Date.now();
  assert.deepEqual(await ask("PUT", "madad/calls/01abc/lines", { contract: "1.3.0", lines }), [201, { lines: lines.length, contract: "1.3.0" }]);
  assert.equal(wrongIn(events(), { startedAt: now - 30_000, endedAt: now + 30_000 }), null);
});

test("two streams of one side that hear the same sound say the same sentences", async () => {
  const file = join(folder, "two-captions.jsonl");
  const { ask } = await server("two", "--captions", file);
  const token = async () => (await ask("POST", "stt/token", { channels: ["client"] }))[1].grants[0];
  const [old, young] = [await stream(await token()), await stream(await token())];
  // At the pace of a call a run ends in both within a moment. Here the pieces come faster, so neither may run ahead: the
  // engine says every 240 ms of sound how far it is, and between the ends of two sentences there is more than that.
  const behind = (one, sent) => sent - (one.messages.at(-1)?.total_audio_proc_ms ?? 0) > 250;
  for (const [i, piece] of sound(40).entries()) {
    old.socket.send(piece);
    young.socket.send(piece);
    await until(() => !behind(old, (i + 1) * 50) && !behind(young, (i + 1) * 50));
  }
  await Promise.all([old.end(), young.end()]);
  const [first, second] = [old, young].map((one) => numbersIn(one.tokens("original")));
  assert.ok(first.length >= 5, `${first.length} sentences in 40 s`);
  assert.deepEqual(second, first);
  assert.equal(old.tokens("translation"), "", "nobody asked for a translation");
});

test("the numbers of one side never come twice", () => {
  const side = new Sentences("me");
  assert.deepEqual([side.now(), side.ends(1, 0, "a"), side.ends(2, 400, "a"), side.now(), side.ends(1, 5_000, "b"), side.ends(1, 5_100, "c"), side.ends(2, 9_000, "d")], [10_001, 10_001, 10_001, 10_002, 10_002, 10_003, 10_004]);
  // The second stream's sound comes in one piece: it ends two within the moment, and they are two.
  const late = new Sentences("me");
  assert.deepEqual([late.ends(1, 0, "a"), late.ends(2, 100, "a"), late.ends(2, 200, "b"), late.ends(1, 300, "b")], [10_001, 10_001, 10_002, 10_002]);
  // Both in one piece, one stream after the other: each finds its own again.
  const pieces = new Sentences("me");
  assert.deepEqual([..."abc"].map((sound) => pieces.ends(1, 0, sound)), [10_001, 10_002, 10_003]);
  assert.deepEqual([..."abc"].map((sound) => pieces.ends(2, 40, sound)), [10_001, 10_002, 10_003]);
  assert.deepEqual(numbersIn("In 2026 10,001 of 10001 and 20001, not 123456"), [10_001, 20_001]);
});

test("a stream that takes over says the next sentence, not the last one of the stream before once more", () => {
  // As it was measured on Windows: the old stream ends its last one and closes, the new one ends the next sound 440 ms later.
  const side = new Sentences("them");
  assert.deepEqual([side.ends(2, 20_046, "a"), side.ends(2, 20_436, "b"), side.ends(4, 20_876, "c"), side.ends(4, 21_227, "d")], [20_001, 20_002, 20_003, 20_004]);
  // It began in the middle of a sound that both hear: the end tells it, and the next one is the next one.
  const middle = new Sentences("them");
  assert.deepEqual([middle.ends(1, 1_000, "whole"), middle.ends(2, 1_020, "half"), middle.ends(2, 1_340, "next"), middle.ends(1, 1_350, "next")], [20_001, 20_001, 20_002, 20_002]);
  // The call repeats every minute.
  assert.equal(middle.ends(1, 61_000, "whole"), 20_003);
  const clip = Buffer.alloc(3_200);
  for (let i = 0; i < 1_600; i += 1) clip.writeInt16LE(Math.round(Math.sin(i / 9) * i), i * 2);
  assert.equal(soundOf(clip), soundOf(clip.subarray(320)), "where it begins does not matter");
  assert.notEqual(soundOf(clip), soundOf(clip.subarray(0, 2_400)), "another loudest place");
});

test("the app cannot take one side for the echo of the other: they have no words in common but the smallest", () => {
  const words = (text) => new Set(text.toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(Boolean));
  const [me, them] = [words(SPEAKS.me(10_013)), words(SPEAKS.them(20_013))];
  // The app takes a line for an echo when four fifths of its words stand in the other one (services/madad-ear/src/echo.rs).
  assert.deepEqual([...me].filter((word) => them.has(word)), []);
  assert.deepEqual([numbersIn(SPEAKS.me(10_013)), numbersIn(SPEAKS.them(20_013))], [[10_013], [20_013]]);
});

test("without --captions the stand-in is what it was: it knows no captions", async () => {
  const { port, ask } = await server("none");
  assert.deepEqual(await ask("POST", "stt/token", { channels: ["me"] }), [404, { message: "Not found." }]);
  assert.deepEqual(await ask("PUT", "madad/calls/01abc/lines", { lines: [] }), [404, { message: "Not found." }]);
  await assert.rejects(stream({ ws_url: `ws://127.0.0.1:${port}/transcribe-websocket?side=me`, api_key: "snx_temp_pretend", init_messages: [] }));
});
