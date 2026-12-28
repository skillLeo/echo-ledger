// A REAL recording in the built "EchoLedger Test", as the launch's hour-long run makes one (../soak-mac.mjs, ../soak-windows.ps1:
// a virtual sound card, a made-up call, a stand-in server on this machine), with the call window open and something done to the
// computer in the middle. What that script finds about the recording counts, and so does the window: it has to stand all the time.
//
//   node call.mjs --app <app> --out <folder> [--only headset,held,server] [--minutes 180] [--calls 50] [--today <app>]
//
// - second   beside headset, on a Mac and only when it is asked for: the microphone is another sound card than the loudspeaker, and
//            it is changed twice during the recording
// - full     test 12, and only when it is asked for: a steady tone is recorded, first with the computer free and then for
//            two minutes with every processor full, and what is missing in it is counted on each side
// - combined beside headset, on a Mac and only when it is asked for: the microphone is put together from two sound cards with two sample
//            rates, and for 20 s one of them is gone
// - headset  test 3: the microphone is pulled out for 20 s in the middle of a sentence, and plugged in again
// - stops    only when it is asked for, on a Mac: a steady tone is recorded while the Mac's sound service stands still some times, for
//            60 ms to 4 s and twice within a second; the other side has to be back within two seconds, and the microphone loses no more
//            than the stop and one opening
// - apart    the same with two sound cards: one plays, the other one is the microphone
// - quiet    the same two cards, and the one that plays says nothing at the stop and 20 s after it: nothing may be cut meanwhile, and
//            what it plays then has to be there at once
// - healthy  two cards, the other side says nothing, and the microphone changes 24 times: each time the app opens a second tap beside a
//            recording that is whole. Then come short single words. Nothing may be cut for them, and nothing may be missing
// - pressed  Stop is pressed while the sound service stands still for 4 s, begun a moment after a short stop
// - slow     like apart, and the app's second tap needs five seconds each time: the other side has so much more to be back
// - hangs    like apart, and the app's second tap never answers: the recording is left alone, whatever happens to the other side
// - held     test 5, in part: the app and its page stand still for a minute and go on. That is NOT a closed laptop.
// - server   test 6: nobody answers for two minutes, with captions: every sentence before and after it stands in the call once
// - person   somebody is picked in the call window before "Everybody said yes": the live captions are asked for with that person,
//            so that they know the names that were corrected for them. On a Mac only
// - asked    only when it is asked for, on a Mac, and before any other: the app was never allowed anything. macOS asks at the first
//            recording, for the microphone and for the computer's sound, and nobody answers for twenty seconds each time. The app goes on
//            meanwhile, says nothing wrong, and the recording begins by itself after the yes
// - behind   the same moment, and the question is about another program: while it stands, no program can open the sound. The app says so
//            within fifteen seconds, at each press, and records as ever once somebody answered
// - long     test 10: nothing is done, for --minutes (180), with captions; the memory of the app and of its page every minute. Both
//            sides hear the same voice, so whatever only one of the two files has is missing in the other
// - clean    the same, and this test does not look into the app: its memory was measured every minute, which holds it still for a moment,
//            and in the three hours of 27 December 2026 12 of the 20 stops that the app listed came just then
// - pair     "clean" and "witness" together: nothing looks into the app, and a simple recorder of its own listens beside it
// - witness  the same as "long" on a Mac, and a program of its own listens beside the app with a tap of its own: it says for each hole whether
//            the sound had stood still, and whether a second tap had the voice
// - fifty    --calls (50) calls in one run of the app, with captions: 49 of 20 s, and one of three minutes that is looked at like
//            the others above
// - processor  the app that people have today (--today) and this one record in turn, twice each, with captions: how much of the
//            processor each takes, the app and its page together
//
// Made-up sound only. It changes the machine's sound, sign-in and permissions, so it runs on a machine of GitHub's and nowhere
// else. Plain Node, no packages.
import { execFile, execFileSync, spawn } from "node:child_process";
import { appendFileSync, closeSync, existsSync, fstatSync, mkdirSync, openSync, readFileSync, readSync, statSync, writeFileSync } from "node:fs";
import { availableParallelism, constants, cpus, getPriority, release, setPriority, tmpdir } from "node:os";
import { basename, dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { promisify } from "node:util";
import { answer, now, sleep } from "./smoke.mjs";
import { heardForPerson, rowsOf } from "./person.mjs";
import { makeTapLook, opened } from "./tap-look.mjs";
import { afterQuiet, afterStops, arrival, besideSays, bothSides, call as judge, full, healthy, heldSound, heldStill, holes, manyCalls, minutes, missedBeside, oneSided, places, pressedInside, processor, question, worse } from "./verdict.mjs";
import { counts, read, wrongIn } from "../madad-window/lines.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const mac = process.platform === "darwin";
if (process.env.GITHUB_ACTIONS !== "true" || process.env.RUNNER_ENVIRONMENT !== "github-hosted") {
  console.error("This changes the computer's sound, sign-in and permissions: it runs on a machine of GitHub's only.");
  process.exit(2);
}
const options = { only: "headset,held,server", minutes: "180", calls: "50" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
const out = resolve(options.out);
mkdirSync(out, { recursive: true });
/** The build that is tested, EchoLedger Test or the app for people, and the app that people have today: only `processor` needs it. */
const RELEASED = "com.echoledger.desktop";
const nameOf = (path) => (mac ? execFileSync("plutil", ["-extract", "CFBundleIdentifier", "raw", join(path, "Contents", "Info.plist")], { encoding: "utf8" }).trim() : basename(path) === "echoledger-test.exe" ? `${RELEASED}.test` : RELEASED);
const NEW = { path: resolve(options.app), identifier: nameOf(resolve(options.app)) };
const TODAY = options.today && { path: resolve(options.today), identifier: RELEASED };

const run = (file, args) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
const computer = (...args) => run("pwsh", ["-NoProfile", "-File", join(here, "computer-windows.ps1"), ...args.map(String)]);
const list = (pattern) => run("sh", ["-c", `pgrep -f "$1" || true`, "sh", pattern]).split("\n").filter(Boolean).map(Number);
const windows = (pid) => answer(mac ? run("osascript", ["-l", "JavaScript", join(here, "windows-mac.js"), String(pid)]) : computer("-Windows", pid));

// Not "headset": the test of that name has its folder there.
const headset = join(out, "headset-tool");
if (mac) run("swiftc", [join(here, "headset.swift"), "-o", headset]);

/** The stand-in server's process, which soak-*.mjs starts. */
const standIn = () => Number(mac ? list("soak-stand-in.mjs")[0] : run("pwsh", ["-NoProfile", "-Command", "(Get-CimInstance Win32_Process -Filter \"Name='node.exe'\" | Where-Object CommandLine -like '*soak-stand-in.mjs*').ProcessId"]));
/** The app's own process. */
const theApp = ({ path }) => Number(mac ? list(`${path}/Contents/MacOS/`)[0] : run("pwsh", ["-NoProfile", "-Command", `(Get-Process -Name ${basename(path, ".exe")} | Sort-Object StartTime | Select-Object -First 1).Id`]));
/** A program and all it started stand still, or go on. On a Mac the page's process is the system's child and not the app's. */
function still(pid, hold, page = false) {
  if (!mac) return computer(hold ? "-Hold" : "-Let", pid);
  for (const one of [pid, ...(page ? list("com.apple.WebKit.WebContent") : [])]) run("kill", [hold ? "-STOP" : "-CONT", String(one)]);
}

/** A second sound card on a Mac, and a voice that only its microphone hears. It is a device like a USB microphone, and the headset
 *  above is not: that one is put together from others, and the app has to take it apart, because a Mac takes no such device into the
 *  one that the app makes for itself. */
const SECOND = "BlackHole 16ch";
let voice = null;
const microphone = (name) => run("SwitchAudioSource", ["-t", "input", "-s", name]);
const secondSpeaks = () => { voice = spawn("sh", ["-c", 'while :; do say -a "$1" "one two three four five six seven eight nine ten"; done', "sh", SECOND], { stdio: "ignore", detached: true }); };
/** The whole group: the shell and what it says at that moment. */
const silence = () => { if (voice) process.kill(-voice.pid, "SIGKILL"); voice = null; };

/** What the app says of a microphone that is put together from two cards: both, one, and both again, and never another microphone. */
function bothParts(folder) {
  const log = readFileSync(join(folder, "app-err.txt"), "utf8");
  const said = [...log.matchAll(/the microphone is a combined device; (\d+) of its (\d+) microphones are recorded/g)].map(([, some, all]) => `${some} of ${all}`)
    // It may open anew on the same ones.
    .filter((one, i, all) => one !== all[i - 1]);
  const wrong = /the combined microphone gives no sound|could not open with the combined microphone/.exec(log);
  if (wrong || said.join() !== "2 of 2,1 of 1,2 of 2") throw new Error(`the app said: ${said.join(", ") || "nothing of a combined microphone"}${wrong ? `; ${wrong[0]}` : ""}`);
  return "both microphones were recorded, then the one that was left, then both";
}

/** What "full" keeps: programs that take every processor, the recorder beside the app, and how it stood at each moment.
 *  FULL_EACH: how many busy programs for each processor (2). FULL_APP: the app's own priority from its start on, in Windows' words:
 *  Normal, as after a person's double-click, or BelowNormal, as from Windows' task scheduler. */
const load = { burners: [], reference: null, said: "", marks: {}, files: null, each: Number(process.env.FULL_EACH || 2), app: process.env.FULL_APP || "Normal", ranks: null, grown: { free: [], full: [] }, born: 0, look: null };
/** Windows' "BelowNormal" as we say it. */
const words = (rank) => rank.replace(/(?<=.)([A-Z])/g, " $1").toLowerCase();
/** How long the microphone's file is, looked at again and again, to see how late the sound comes. */
function growing(recording, when) {
  clearInterval(load.look);
  const file = openSync(join(recording, "mic.wav"), "r");
  load.born = fstatSync(file).birthtimeMs;
  load.look = setInterval(() => load.grown[when].push([Date.now(), fstatSync(file).size]), 20);
}
/** Windows' word for a priority, by the number Node gives it. */
const RANKS = Object.fromEntries(Object.entries(constants.priority).map(([name, value]) => [value, name.replace("PRIORITY_", "").toLowerCase().replaceAll("_", " ")]));
const rank = (pid) => { try { return RANKS[getPriority(pid)] ?? String(getPriority(pid)); } catch (error) { return error.code; } };
const REFERENCE = join(tmpdir(), "el-reference.wav");
const mark = (name, recording) => {
  const times = cpus().reduce((sum, { times }) => ({ idle: sum.idle + times.idle, all: sum.all + Object.values(times).reduce((a, b) => a + b, 0) }), { idle: 0, all: 0 });
  load.marks[name] = { at: Date.now(), bytes: readFileSync(join(recording, "mic.wav")).length, ...times };
};
/** The samples of a WAV file, from behind the word "data" and its length on: a Mac's own recorder writes more before it than the app. */
const sound = (file) => { const bytes = readFileSync(file); const from = bytes.indexOf("data", 12, "latin1") + 8; return new Int16Array(bytes.buffer.slice(bytes.byteOffset + from, bytes.byteOffset + bytes.length - ((bytes.length - from) % 2))); };
/** A program of ours goes before the others; on a Mac only the computer's keeper may give that. */
const ahead = (pid) => (mac ? run("sudo", ["-n", "renice", "-n", "-14", "-p", String(pid)]) : setPriority(pid, constants.priority.PRIORITY_HIGH));

/** Another recorder beside the app, begun before it, for so many seconds. */
function recordBeside(seconds) {
  const recorder = join(out, "recorder");
  if (mac) run("swiftc", [join(here, "recorder-mac.swift"), "-o", recorder]);
  const child = mac ? spawn(recorder, [REFERENCE, String(seconds)], { stdio: ["ignore", "pipe", "pipe"] })
    : spawn("pwsh", ["-NoProfile", "-File", join(here, "computer-windows.ps1"), "-Reference", REFERENCE, "-Seconds", String(seconds)], { stdio: ["ignore", "pipe", "pipe"] });
  if (mac) ahead(child.pid);
  load.said = "";
  for (const some of [child.stdout, child.stderr]) some.setEncoding("utf8").on("data", (text) => (load.said += text));
  load.reference = { ended: new Promise((end) => child.on("close", end)) };
}

/** When the app of "held" stood still, and its two files a while after it. */
const held = { from: null, until: 0, files: null };

/** The three moments as places in the sound of the app's files, and of the recorder beside it. */
async function measured() {
  const { free, busy, over } = load.marks;
  if (!over || !load.files) return { result: "not measured", words: "the recording could not be read while it ran" };
  const from = (at) => (free.bytes - 44) / 2 + (at - free.at) * 16;
  const of = (side) => ({ free: holes(side, from(free.at) - 40 * 16_000, from(busy.at) - 32_000), full: holes(side, from(busy.at), from(over.at)) });
  const [mic, system] = load.files.map(of);
  // When each hole stands, on every side: seconds after 40 s before "free", so that they can be laid over each other.
  const [begin, end] = [free.at - 40_000, over.at + 30_000];
  const where = { begins: new Date(begin).toISOString(), full: (busy.at - begin) / 1000, over: (over.at - begin) / 1000 };
  [where.mic, where.system] = load.files.map((side) => places(side, from(begin), from(end)));
  let reference = null;
  try {
    await load.reference.ended;
    const begun = JSON.parse(load.said).from;
    const [beside, at] = [sound(REFERENCE), (time) => (time - begun) * 16];
    const heard = holes(beside, at(busy.at), at(over.at));
    if (heard.heard) reference = { full: heard, free: holes(beside, at(free.at - 40_000), at(busy.at - 2_000)) };
    where.reference = places(beside, at(begin), at(end));
  } catch (error) { console.log(`  the recorder beside it: ${load.said.trim().slice(0, 300) || error.message}`); }
  let windowsSays = await load.windows;
  try { windowsSays = JSON.parse(windowsSays); } catch { /* It stays as it was said. */ }
  console.log(`  the holes, [second, ms]: ${JSON.stringify(where)}`);
  if (windowsSays) console.log(`  Windows says: ${JSON.stringify(windowsSays)}`);
  const late = { free: arrival(load.grown.free, load.born), full: arrival(load.grown.full, load.born) };
  // What the app itself says when Windows refuses it the priority or the room for the sound.
  const log = readFileSync(join(out, "full", "app-err.txt"), "utf8").split("\n").filter((line) => /smallest buffer|priority/.test(line)).map((line) => line.trim());
  const taken = 1 - (over.idle - busy.idle) / (over.all - busy.all);
  writeFileSync(join(out, "full-counted.json"), JSON.stringify({ marks: load.marks, load: taken, each: load.each, ranks: load.ranks, windowsSays, mic, system, reference, where, late, log, born: load.born, grown: load.grown }));
  // Windows' own word counts, where it was heard.
  const ranks = windowsSays?.load ? { ...load.ranks, load: words(windowsSays.load), app: words(windowsSays.app), percent: windowsSays.percent, threads: windowsSays.threads } : load.ranks;
  return full({ mic, system, reference, load: taken, each: load.each, ranks, wanted: words(load.app), late, log });
}

/** The Mac's sound service and its drivers stand still, once or some times with `between` ms in between. tap-mac.swift does it, to the ms. */
const halts = { jumps: [], look: null, program: join(out, "stopper"), between: 400, done: [], from: null, files: null, tone: null, rounds: [], lines: [] };
/** The app's own lines about a stop, its second tap and what of the other side never came. */
const SOUND = /stood still|last opening|opened anew|opening the stream again|listener|the person is told|warning about the other side|was missing for/;
/** The app waits 3 s from one opening to the next, and longer when it did not help: with more time between them each stop has its own. */
const halting = [
  ...[[70, 60], [90, 400], [115, 4_000], [150, 300, 300], [195, 150]].map(([second, ...times]) => [second, `the sound service stood still for ${times.join(" and ")} ms`, ({ recording }) => halt(times, recording)]),
  [240, "the sound is read", ({ recording }) => { halts.files = ["mic.wav", "system.wav"].map((name) => sound(join(recording, name))); }]
];
function stopper() {
  if (!mac) throw new Error("only on a Mac");
  run("swiftc", ["-O", join(here, "tap-mac.swift"), "-o", halts.program]);
  Object.assign(halts, { done: [], from: null, files: null, rounds: [], lines: [] });
}
/** The app's tap hears every program, so also the one that plays the microphone's tone. This faint, the tone is nobody who speaks for the app
 *  (src-tauri/src/audio/health.rs, HEARD_LEVEL), and a hole in it is still seen: it is 49 steps of a file high. */
const FAINT = 0.0015;
/** As on most Macs: the microphone is another device than the one that plays. It hears a tone of its own. */
function twoCards(loud = 0.2) {
  stopper();
  halts.jumps = [];
  halts.tone = told([halts.program, "--tone", SECOND, "480", String(loud)], (one) => { if (one.jump) halts.jumps.push([one.at, one.jump]); else console.log(`  the tone: ${JSON.stringify(one)}`); });
  microphone(SECOND);
}
/** A program that says one line of JSON after the other. */
function told([program, ...args], hear) {
  const child = spawn(program, args, { stdio: ["ignore", "pipe", "inherit"] });
  child.on("error", (error) => console.log(`  ${basename(program)}: ${error.message}`));
  let rest = "";
  child.stdout.setEncoding("utf8").on("data", (text) => {
    const lines = (rest + text).split("\n");
    rest = lines.pop();
    // Whatever such a program says, the recording is looked at to its end.
    for (const line of lines) try { hear(JSON.parse(line)); } catch (error) { console.log(`  ${basename(program)} said: ${line.slice(0, 200)} (${error.message})`); }
  });
  return child;
}
/** The player of the other side's tone stands still, or goes on. */
const player = (goesOn) => run("pkill", [goesOn ? "-CONT" : "-STOP", "-x", "afplay"]);
async function halt(times, recording, between = halts.between) {
  // The drivers' process is not on every Mac, and pgrep that finds nothing ends with an error.
  const pids = ["pgrep -x coreaudiod", "pgrep -f Core-Audio-Driver-Service"].flatMap((find) => run("sh", ["-c", `${find} || true`]).split("\n")).filter(Boolean).join(",");
  if (!pids) throw new Error("no process of the sound service was found");
  // The moment and the length of the file belong together: they say where in the files a stop is.
  halts.from ??= { at: Date.now(), bytes: statSync(join(recording, "mic.wav")).size };
  const at = Date.now();
  let stood = 0;
  for (const [i, ms] of times.entries()) {
    if (i) await sleep(between);
    // This script goes on meanwhile: it notes when the app says something, and when Stop is pressed.
    stood += JSON.parse((await promisify(execFile)("sudo", ["-n", halts.program, "--stop", String(ms), pids])).stdout).stopped;
  }
  halts.done.push({ at, ms: Date.now() - at, stood, times: times.length });
}
/** The rounds of `healthy`: the microphone changes to the other card and back, a second tap opens, and three words come. */
const ROUNDS = 24;
const ROUND_S = 10;
const LENGTHS = [120, 180, 250, 400, 150, 300, 200, 350];
const spoken = { orders: join(out, "words.txt"), rounds: [], words: [], child: null };
const speak = (ms) => appendFileSync(spoken.orders, `${ms}\n`);
const changing = Array.from({ length: ROUNDS }, (_, i) => {
  const from = 66 + i * ROUND_S;
  // The app opens nothing anew within 3 s of an opening: most words come later, some at once.
  const first = i % 3 ? 6.4 : 4;
  return [
    [from, "another microphone", () => { spoken.rounds.push({ change: Date.now() }); microphone("BlackHole 2ch"); }],
    [from + 1.6, "and the first one again", () => { microphone(SECOND); spoken.rounds.at(-1).back = Date.now(); }],
    ...[first, first + 1, first + 2].map((after, word) => [from + after, "a short word", () => speak(LENGTHS[(i * 3 + word) % LENGTHS.length])])
  ];
}).flat();
function untouched(summary) {
  if (!halts.files) return { result: "not measured", words: "the recording could not be read while it ran" };
  const place = (at) => (halts.from.bytes - 44) / 2 + (at - halts.from.at) * 16;
  const [mic, system] = halts.files;
  const lines = halts.lines.map(({ at, line }) => [place(at), line]);
  const all = {
    mic, system, lines,
    rounds: spoken.rounds.filter(({ back }) => back).map(({ change, back }, i, some) => ({ change: place(change), back: place(back), until: place(some[i + 1]?.change ?? back + 6_000) })),
    words: spoken.words.map(([at, ms]) => [place(at), ms]),
    jumps: halts.jumps.map(([at, ms]) => [place(at), ms]),
    failures: summary ? summary.failures : ["its own script ended without a summary"],
    taps: /^macOS (16|26)\./.test(machine)
  };
  const seconds = (some) => some.map(([at, what]) => [Math.round(at / 160) / 100, what]);
  console.log(`  the app's lines, [second, line]: ${JSON.stringify(seconds(lines))}`);
  console.log(`  the microphone's card stood still, [second, ms]: ${JSON.stringify(seconds(all.jumps))}`);
  writeFileSync(join(out, "healthy-counted.json"), JSON.stringify({ rounds: all.rounds, words: seconds(all.words), jumps: seconds(all.jumps), lines: seconds(lines), mic: places(mic, all.rounds[0]?.change ?? 0, mic.length) }));
  return healthy(all);
}
async function halted(name, summary) {
  if (!halts.files) return { result: "not measured", words: "the recording could not be read while it ran" };
  if (!halts.done.length) return { result: "not measured", words: "the sound service was never stopped" };
  const place = (at) => (halts.from.bytes - 44) / 2 + (at - halts.from.at) * 16;
  const stops = halts.done.map((one) => ({ ...one, at: place(one.at) }));
  const log = readFileSync(join(out, name, "app-err.txt"), "utf8").split("\n").filter((line) => SOUND.test(line)).map((line) => line.replace(/^.*capture: /, "").trim());
  const [mic, system] = halts.files;
  const where = (side) => places(side, stops[0].at - 16_000, side.length);
  // When the app said each line, in the same count: what the microphone lost as a second tap opened or closed stands beside it.
  const lines = halts.lines.map(({ at, line }) => [Math.round((place(at) - stops[0].at) / 160 + 100) / 100, line]);
  console.log(`  the microphone's holes, [second, ms]: ${JSON.stringify(where(mic))}`);
  console.log(`  the app's lines, [second, line]: ${JSON.stringify(lines)}`);
  const failures = summary ? summary.failures : ["its own script ended without a summary"];
  if (name === "quiet") {
    const rounds = halts.rounds.map(({ quiet, again }, i) => ({ ...stops[i], quiet: place(quiet), again: place(again), until: i + 1 < halts.rounds.length ? place(halts.rounds[i + 1].quiet) : Math.min(mic.length, system.length) }));
    writeFileSync(join(out, `${name}-counted.json`), JSON.stringify({ from: halts.from, rounds, mic: where(mic), system: where(system), log, lines }));
    return afterQuiet({ mic, system, rounds, log, failures });
  }
  let beside = null;
  try {
    await load.reference.ended;
    // With one sound card it hears what the app hears on both sides, with two only the microphone.
    beside = { sound: sound(REFERENCE), begins: place(JSON.parse(load.said).from), both: name === "stops" };
  } catch (error) { console.log(`  the recorder beside it: ${load.said.trim().slice(0, 300) || error.message}`); }
  writeFileSync(join(out, `${name}-counted.json`), JSON.stringify({ from: halts.from, stops, mic: where(mic), system: where(system), begins: beside?.begins, beside: beside && places(beside.sound, 0, beside.sound.length), log, lines }));
  return afterStops({ mic, system, stops, beside, log, failures, listener: tests[name].listener });
}

/** Both files of a long recording, compared as they grow, and what TapLook had beside the app. */
const both = { first: null, letters: "", beside: null, said: "", load: [], look: null };
const PIECE = 3_200;
function compare(recording) {
  const files = ["mic.wav", "system.wav"].map((name) => join(recording, name));
  const sizes = files.map((file) => statSync(file).size);
  both.first ??= { at: Date.now(), bytes: sizes[0] };
  const from = 44 + both.letters.length * PIECE;
  const bytes = Math.floor((Math.min(...sizes) - from) / PIECE) * PIECE;
  if (bytes <= 0) return;
  both.letters += bothSides(...files.map((file) => {
    const [open, some] = [openSync(file, "r"), new Int16Array(bytes / 2)];
    try { readSync(open, some, 0, bytes, from); } finally { closeSync(open); }
    return some;
  }));
}
function listenBeside(seconds) {
  both.beside = { child: null, jumps: [], heard: [] };
  both.beside.child = opened(halts.look, [join(out, "orders.txt"), String(seconds), "app"], join(out, "witness-said.jsonl"), (one) => {
    if (one.error || one.opened) both.said += `${JSON.stringify(one)} `;
    if (!one.frames) return;
    both.beside.heard.push([Date.now(), besideSays(one)]);
    if (one.jumps) both.beside.jumps.push([Date.now(), Math.round(Math.abs(one.jumped) * 1000 / (one.rate || 48_000))]);
  });
}
/** What the two files and the program beside the app say of the whole recording. */
function compared(name) {
  const second = (at) => Math.round(((both.first.bytes - 44) / 2 / 16_000 + (at - both.first.at) / 1000) * 100) / 100;
  if (!both.first) return { result: "not measured", words: "the two files were never read" };
  const [jumps, heard] = both.beside ? [both.beside.jumps, both.beside.heard].map((some) => some.map(([at, what]) => [second(at), what])) : [];
  const lines = halts.lines.map(({ at, line }) => [second(at), line]);
  console.log(`  the app's lines, [second, line]: ${JSON.stringify(lines)}`);
  if (both.beside) console.log(`  the program beside it: ${both.said.trim() || "said nothing"}; its jumps, [second, ms]: ${JSON.stringify(jumps)}`);
  const load = both.load.map(([at, percent]) => [second(at), percent]);
  writeFileSync(join(out, `${name}-both.json`), JSON.stringify({ letters: both.letters, lines, jumps, heard, load }));
  const found = oneSided(both.letters, { minutes: tests[name].minutes, beside: heard?.length ? { jumps, heard } : null, load });
  return { ...found, words: `${found.words}${both.beside && !heard.length ? "; the program beside it heard nothing at all" : ""}${heard?.length ? `; ${missedBeside(heard)}` : ""}; the app opened its sound anew ${lines.filter(([, line]) => line.includes("opened anew")).length} times` };
}
/** How busy the whole computer was in each second. */
function watchLoad() {
  const times = () => cpus().reduce((sum, { times: one }) => ({ idle: sum.idle + one.idle, all: sum.all + Object.values(one).reduce((a, b) => a + b, 0) }), { idle: 0, all: 0 });
  let last = times();
  both.look = setInterval(() => {
    const next = times();
    if (next.all > last.all) both.load.push([Date.now(), Math.round(100 * (1 - (next.idle - last.idle) / (next.all - last.all)))]);
    last = next;
  }, 1_000);
}
const hours = (beside, light = false) => ({
  light,
  before: () => { if (beside) halts.look = makeTapLook(out, { allowed: true }).app; },
  minutes: Number(options.minutes),
  words: `${options.minutes} minutes recorded: the app's memory and its page's stayed within their bounds`,
  captions: true,
  both: true,
  signedIn: () => {
    Object.assign(both, { first: null, letters: "", beside: null, said: "", load: [] });
    watchLoad();
    halts.lines = [];
    if (beside) listenBeside(Number(options.minutes) * 60 + 60);
  },
  events: Array.from({ length: Number(options.minutes) }, (_, i) => [i * 60 + 55, "both files were compared", ({ recording }) => compare(recording)]),
  over: () => { clearInterval(both.look); both.beside?.child.end(); }
});

/** Two sound cards, and the stops. `listener`: how the app's second tap is held up, which only EchoLedger Test can do. */
const apart = (name, listener) => ({
  minutes: 5,
  steady: true,
  listener,
  signedIn: () => { twoCards(); recordBeside(290); },
  events: halting,
  verdict: (summary) => halted(name, summary),
  over: () => halts.tone?.kill("SIGKILL")
});

const tests = {
  stops: { minutes: 5, steady: true, signedIn: () => { stopper(); recordBeside(290); }, events: halting, verdict: (summary) => halted("stops", summary) },
  apart: apart("apart"),
  healthy: {
    minutes: 6,
    steady: true,
    signedIn: () => {
      twoCards(FAINT);
      writeFileSync(spoken.orders, "");
      Object.assign(spoken, { rounds: [], words: [] });
      spoken.child = told([halts.program, "--words", "BlackHole 2ch", "480", spoken.orders], (one) => { if (one.word) spoken.words.push([one.at, one.word]); else console.log(`  the words: ${JSON.stringify(one)}`); });
    },
    events: [
      [62, "the other side says nothing", ({ recording }) => { halts.from = { at: Date.now(), bytes: statSync(join(recording, "mic.wav")).size }; player(false); }],
      ...changing,
      [66 + ROUNDS * ROUND_S, "the other side speaks on", () => player(true)],
      [66 + ROUNDS * ROUND_S + 8, "the sound is read", ({ recording }) => { halts.files = ["mic.wav", "system.wav"].map((name) => sound(join(recording, name))); }]
    ],
    verdict: untouched,
    over: () => { player(true); halts.tone?.kill("SIGKILL"); spoken.child?.kill("SIGKILL"); }
  },
  pressed: {
    minutes: 2,
    steady: true,
    signedIn: () => twoCards(),
    // The recording's own script presses Stop when the two minutes are over.
    events: [[116.8, "the sound service stood still for 100 ms and, 0.3 s later, for 4 s", ({ recording }) => halt([100, 4_000], recording, 300)]],
    verdict: (summary, { endedAt }) => {
      const log = halts.lines.map(({ line }) => line);
      const at = halts.done.length ? endedAt + (Date.now() - now()) - halts.done[0].at : NaN;
      return pressedInside({ summary, stops: halts.done, at, log });
    },
    over: () => halts.tone?.kill("SIGKILL")
  },
  slow: apart("slow", "slow"),
  hangs: apart("hangs", "hangs"),
  quiet: {
    minutes: 4,
    steady: true,
    signedIn: () => twoCards(FAINT),
    // The recording's own script listens to the last ten seconds of each minute: the tone is there then.
    events: [
      ...[[62, 400], [122, 4_000]].flatMap(([second, ms]) => [
        [second, "the other side says nothing", ({ recording }) => { halts.from ??= { at: Date.now(), bytes: statSync(join(recording, "mic.wav")).size }; player(false); halts.rounds.push({ quiet: Date.now() }); }],
        [second + 5, `the sound service stood still for ${ms} ms`, ({ recording }) => halt([ms], recording)],
        [second + 27, "the other side speaks again", () => { player(true); halts.rounds.at(-1).again = Date.now(); }]
      ]),
      [200, "the sound is read", ({ recording }) => { halts.files = ["mic.wav", "system.wav"].map((name) => sound(join(recording, name))); }]
    ],
    verdict: (summary) => halted("quiet", summary),
    over: () => { player(true); halts.tone?.kill("SIGKILL"); }
  },
  full: {
    minutes: 4,
    steady: true,
    signedIn: () => {
      recordBeside(225);
      // What is done at each moment is done in time, also when every processor is full.
      ahead(process.pid);
    },
    events: [
      [60, "looked at with the computer free", ({ recording }) => { mark("free", recording); growing(recording, "free"); }],
      [70, "every processor full", ({ app, recording }) => {
        mark("busy", recording);
        growing(recording, "full");
        load.burners = Array.from({ length: availableParallelism() * load.each }, () => spawn(process.execPath, ["-e", "for (;;) Math.sqrt(Math.random())"], { stdio: "ignore" }));
        const begun = load.burners.map(({ pid }) => rank(pid));
        load.burners.forEach(({ pid }) => setPriority(pid, constants.priority.PRIORITY_NORMAL));
        load.ranks = { app: rank(app), load: [...new Set(load.burners.map(({ pid }) => rank(pid)))].join(", "), begun: [...new Set(begun)].join(", ") };
        if (!mac) {
          // Beside everything else, and before it: Windows itself says what stands above what, and what the app got.
          const child = spawn("pwsh", ["-NoProfile", "-File", join(here, "computer-windows.ps1"), "-Ranks", String(app), "-Other", String(load.burners[0].pid), "-Seconds", "90"], { stdio: ["ignore", "pipe", "pipe"] });
          let said = "";
          for (const some of [child.stdout, child.stderr]) some.setEncoding("utf8").on("data", (text) => (said += text));
          load.windows = new Promise((end) => child.on("close", () => end(said.trim())));
        }
        console.log(`  the app: ${load.ranks.app}; the ${load.burners.length} busy programs: ${load.ranks.load} (they began as ${load.ranks.begun})`);
      }],
      [190, "the computer is free again", ({ recording }) => { clearInterval(load.look); mark("over", recording); load.burners.forEach((one) => one.kill("SIGKILL")); }],
      [225, "the sound is read", ({ recording }) => { load.files = ["mic.wav", "system.wav"].map((name) => sound(join(recording, name))); }]
    ],
    verdict: measured,
    over: () => { clearInterval(load.look); load.burners.forEach((one) => one.kill("SIGKILL")); if (!mac) setPriority(constants.priority.PRIORITY_NORMAL); }
  },
  second: {
    minutes: 4,
    words: "a second sound card was the microphone, then the first one for 20 s, then the second again: the recording went on, both sides, right length",
    signedIn: () => {
      if (!mac) throw new Error("only on a Mac");
      secondSpeaks();
      microphone(SECOND);
    },
    events: [
      [70, "the first microphone", () => microphone("BlackHole 2ch")],
      [90, "the second microphone", () => microphone(SECOND)]
    ],
    over: silence
  },
  combined: {
    minutes: 4,
    words: "the microphone was put together from two sound cards, and one of them was gone for 20 s: the recording went on, both sides, right length",
    signedIn: () => {
      if (!mac) throw new Error("only on a Mac");
      secondSpeaks();
      run(headset, ["two"]);
    },
    events: [
      [70, "one card out", () => run(headset, ["one"])],
      [90, "both cards", () => run(headset, ["both"])]
    ],
    more: bothParts,
    over: () => { silence(); run(headset, ["out"]); }
  },
  headset: {
    minutes: 4,
    words: "the microphone was pulled out for 20 s and plugged in again: the recording went on, both sides, right length",
    // On a Mac the headset is the microphone before the recording starts. The cable's one is that on Windows by itself.
    signedIn: () => { if (mac) run(headset, ["in"]); },
    events: [
      [70, "headset out", () => (mac ? run(headset, ["out"]) : computer("-Microphone", "off"))],
      [90, "headset in", () => (mac ? run(headset, ["in"]) : computer("-Microphone", "on"))]
    ]
  },
  held: {
    minutes: 4,
    words: "the app and its page stood still for a minute and went on",
    events: [
      // The length of the file once it stands still says where in it that moment is.
      [70, "held", ({ app, recording }) => { still(app, true, true); held.from = { at: now(), bytes: readFileSync(join(recording, "mic.wav")).length }; }],
      [130, "let go", ({ app }) => { held.until = now(); still(app, false, true); }],
      [215, "the sound is read", ({ recording }) => { held.files = ["mic.wav", "system.wav"].map((name) => sound(join(recording, name))); }]
    ],
    expected: heldStill,
    more: (folder) => {
      const log = readFileSync(join(folder, "app-err.txt"), "utf8").split("\n").filter((line) => /stood still|silence|missing|a gap|slept|stalled|no sound/i.test(line)).map((line) => line.trim());
      const [mic, system] = held.files;
      return heldSound({ mic, system }, { from: (held.from.bytes - 44) / 2, seconds: (held.until - held.from.at) / 1000 }, log);
    }
  },
  server: {
    minutes: 5,
    words: "nobody answered for two minutes: the recording went on without a gap and was sent afterwards",
    captions: true,
    away: ["server away", "server back"],
    events: [
      [70, "server away", ({ server }) => still(server, true)],
      [190, "server back", ({ server }) => still(server, false)]
    ]
  },
  person: { minutes: 2, words: "somebody was picked before the yes", captions: true, person: "Nova Clinics", events: [] },
  asked: { minutes: 2, words: "it recorded after the yes", question: "own", events: [] },
  behind: { minutes: 2, words: "it recorded after the yes", question: "other", events: [] },
  long: hours(false),
  clean: hours(false, true),
  pair: hours(true, true),
  witness: hours(true),
  fifty: { minutes: 3, calls: Number(options.calls), captions: true, events: [] },
  processor: { minutes: 6, captions: true, events: [] }
};

/** The sentences of the captions, counted (../madad-window/lines.mjs). Their file has the computer's clock, this script its own. */
function captioned(file, words, { startedAt, endedAt, done, away }) {
  const events = existsSync(file) ? read(readFileSync(file, "utf8")) : [];
  const clock = Date.now() - now();
  const when = (what) => done.find((one) => one.what === what).at + clock;
  const wrong = wrongIn(events, { startedAt: startedAt + clock, endedAt: endedAt + clock, away: away ? { from: when(away[0]), to: when(away[1]) } : null });
  if (wrong) return { result: "FAILED", words: wrong };
  const { sentences, lines, streams } = counts(events);
  return { words: `${words}; ${sentences} sentences on ${streams} streams stand once each in ${lines} lines` };
}

/** Whether every stream of the call was asked for with the person who was picked. */
function heardFor(file, summary, name, words) {
  const people = JSON.parse(readFileSync(join(here, "..", "..", "..", "docs", "api-samples", "clients.json"), "utf8")).data;
  const [asks, requests] = [file, join(dirname(file), "requests.jsonl")].map((one) => (existsSync(one) ? read(readFileSync(one, "utf8")) : []));
  return heardForPerson({ asks: asks.filter((one) => one.asks), id: people.find((one) => one.name === name).id, picked: summary?.person, requests }, words);
}

/** In turn, so that a machine that gets slower meanwhile is no app's fault. */
async function inTurn(name) {
  if (!TODAY) return { result: "not measured", words: "today's app was not given (--today)" };
  const runs = [];
  for (const [i, app] of [TODAY, NEW, TODAY, NEW].entries()) {
    const { summary, seen, startedAt, endedAt, folder } = await record(name, app, `${name}-${i + 1}`);
    const rows = join(folder, "soak.csv");
    runs.push({ app: app === TODAY ? "today" : "new", summary, seen, startedAt, endedAt, minutes: existsSync(rows) ? minutes(readFileSync(rows, "utf8")) : [] });
  }
  return processor(runs);
}

/** One recording of the app `built`. What was seen is kept, and `processor` judges four of them together. */
async function record(name, built = NEW, kept = name) {
  const isToday = built.identifier === RELEASED;
  // The app for people takes its captions another way than the stand-in gives them.
  const test = isToday && name !== "processor" ? { ...tests[name], captions: false } : tests[name];
  if (test.person && !mac) return { result: "not measured", words: "nothing presses the list of people on Windows yet" };
  if (test.question && !mac) return { result: "not measured", words: "only macOS asks" };
  const folder = join(out, kept);
  // What takes a while is done before anything runs.
  test.before?.();
  const child = mac
    ? spawn(process.execPath, [join(here, "..", "soak-mac.mjs"), "--app", built.path, "--minutes", String(test.minutes), "--out", folder, "--identifier", built.identifier, "--calls", String(test.calls ?? 1), ...(test.captions ? ["--captions", "yes"] : []), ...(test.steady ? ["--steady", "yes"] : []), ...(test.light ? ["--light", "yes"] : []), ...(test.listener ? ["--app-env", `ECHOLEDGER_TEST_LISTENER=${test.listener}`] : []), ...(test.person ? ["--person", test.person] : []), ...(test.question ? ["--question", test.question] : [])])
    : spawn("pwsh", ["-NoProfile", "-File", join(here, "..", "soak-windows.ps1"), "-Exe", built.path, "-Minutes", String(test.minutes), "-Out", folder, "-Identifier", built.identifier, "-Calls", String(test.calls ?? 1), ...(test.captions ? ["-Captions"] : []), ...(test.steady ? ["-Steady", "-AppPriority", load.app] : [])]);
  const seen = [];
  const done = [];
  const notes = [];
  /** When each of many calls started and ended. */
  const calls = [];
  let told = 0;
  let startedAt = 0;
  let endedAt = 0;
  let ready = false;
  let said = "";
  const hear = (some) => {
    // The other script's errors are this one's to judge: they are shown, and not as GitHub's own error lines.
    process.stdout.write(String(some).replaceAll("::error", "error").replaceAll("::warning", "warning"));
    said += some;
    // Fifteen seconds before the recording starts.
    if (!ready && /is signed in to the stand-in/.test(said)) {
      ready = true;
      try { test.signedIn?.(); } catch (error) { notes.push(`before the recording: ${error.stderr || error.message}`); }
    }
    for (const [, what] of [...said.matchAll(/Now call \d+ of \d+ (starts|ended)\./g)].slice(told)) {
      told += 1;
      if (what === "starts") calls.push({ startedAt: now(), endedAt: Infinity });
      else calls.at(-1).endedAt = now();
    }
    if (!startedAt && /Recording in /.test(said)) startedAt = now();
    if (startedAt && !endedAt && /Stopped after /.test(said)) endedAt = now();
  };
  child.stdout.setEncoding("utf8").on("data", hear);
  child.stderr.setEncoding("utf8").on("data", hear);
  const ended = new Promise((end) => child.on("close", end));
  let running = true;
  // The app's lines have no time of their own: looked at every 50 ms.
  let read = 0;
  const lines = (test.steady || test.both) && setInterval(() => {
    const file = join(folder, "app-err.txt");
    const text = existsSync(file) ? readFileSync(file, "utf8") : "";
    const whole = text.lastIndexOf("\n") + 1;
    halts.lines.push(...text.slice(read, whole).split("\n").filter((line) => SOUND.test(line)).map((line) => ({ at: Date.now(), line: line.replace(/^.*capture: /, "") })));
    read = Math.max(read, whole);
  }, test.steady ? 50 : 250);
  ended.then(() => { running = false; endedAt ||= now(); clearInterval(lines); });
  const look = (pid) => {
    // To list the windows takes this script many seconds on a full computer, and the next moment would come too late.
    // One look a minute is enough where nothing may disturb the recording.
    if (test.steady || (test.light && seen.length && now() < seen.at(-1).at + 58_000)) return;
    try { seen.push({ at: now(), windows: windows(pid) }); } catch (error) { notes.push(`the windows could not be listed: ${error.message}`); }
  };
  let app = 0;
  while (running && !startedAt) {
    // One run of the app for all of them: its number stays the same.
    if (calls.length) look(app ||= theApp(built));
    await sleep(calls.length ? 1000 : 100);
  }
  if (running) app = theApp(built);

  const doing = (async () => {
    for (const [seconds, what, act] of test.events) {
      while (running && now() < startedAt + seconds * 1000) await sleep(50);
      if (!running) return;
      try {
        await act({ app, get server() { return standIn(); }, recording: said.match(/Recording in (.+)/)[1].trim() });
        done.push({ what, at: now() });
        console.log(`>>> ${what}, ${Math.round((now() - startedAt) / 1000)} s after the recording started`);
      } catch (error) {
        notes.push(`${what}: ${error.stderr || error.message}`);
      }
    }
  })();
  while (running && !endedAt) {
    look(app);
    await sleep(3000);
  }
  await doing;
  await ended;
  const report = join(folder, "summary.json");
  const summary = existsSync(report) ? JSON.parse(readFileSync(report, "utf8")) : null;
  writeFileSync(join(out, `${kept}.json`), JSON.stringify({ startedAt, endedAt, app, calls, done, notes, seen, summary }));
  if (kept !== name) return { summary, seen, startedAt, endedAt, folder };
  if (test.verdict) {
    const result = await test.verdict(summary, { endedAt });
    return { ...result, words: result.words + (notes.length ? ` · ${[...new Set(notes)].slice(0, 3).join(" · ")}` : "") };
  }
  const result = test.calls ? manyCalls({ summary, seen, calls: startedAt ? [...calls, { startedAt, endedAt }] : calls }, test.calls) : judge({ summary, seen, done, startedAt, endedAt }, { words: test.words, expected: test.expected, needs: test.events.map(([, what]) => what), window: !isToday });
  if (test.captions && !test.calls && result.result === "passed") Object.assign(result, captioned(join(folder, "captions.jsonl"), result.words, { startedAt, endedAt, done, away: test.away }));
  // Asked in every case: a recording that fails says nothing about the person.
  const heard = test.person ? heardFor(join(folder, "captions.jsonl"), summary, test.person, test.words) : null;
  if (test.more && result.result === "passed") {
    try { result.words += `; ${test.more(folder)}`; } catch (error) { Object.assign(result, { result: "not measured", words: `${result.words}; its sound could not be read: ${error.message}` }); }
  }
  if (test.both) Object.assign(result, worse(result, compared(name)));
  if (test.question) Object.assign(result, worse(question(summary?.question), result));
  const lengths = summary?.recordedSeconds ? ` (${summary.recordedSeconds} s, the recording says ${summary.declaredSeconds} s)` : "";
  return { ...result, heard, words: result.words + lengths + (notes.length && result.result !== "passed" ? ` · ${[...new Set(notes)].slice(0, 3).join(" · ")}` : "") };
}

const machine = mac ? `macOS ${run("sw_vers", ["-productVersion"])} (${run("uname", ["-m"])})` : `Windows ${release()} (${process.env.PROCESSOR_ARCHITECTURE})`;
const results = [];
for (const name of options.only.split(",")) {
  console.log(`::group::${name}`);
  let result;
  try {
    result = await (name === "processor" ? inTurn(name) : record(name));
  } catch (error) {
    result = { result: "not measured", words: `the test itself broke: ${error.message}` };
  }
  try { tests[name]?.over?.(); } catch { /* It has ended by itself. */ }
  console.log("::endgroup::");
  for (const row of rowsOf(name, result)) {
    results.push(row);
    console.log(`${row.result === "passed" ? "" : "::error::"}${row.name}: ${row.result}: ${row.words}`);
  }
}
writeFileSync(join(out, "results.json"), JSON.stringify({ machine, results }, null, 2));
if (process.env.GITHUB_STEP_SUMMARY) {
  appendFileSync(process.env.GITHUB_STEP_SUMMARY, `### ${machine}: a real recording\n\n| Test | | |\n|---|---|---|\n${results.map((r) => `| ${r.name} | ${r.result} | ${r.words.replaceAll("|", "\\|")} |`).join("\n")}\n`);
}
process.exit(results.every((r) => r.result === "passed") ? 0 : 1);
