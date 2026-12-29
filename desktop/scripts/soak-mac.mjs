// The long-recording soak test on a macOS runner (Apple silicon), for desktop-soak.yml: the Mac build of the app
// records a two-sided call for an hour (or --minutes), as soak-windows.ps1 does on Windows, and this script watches it
// every minute. GitHub's macOS runners run with System Integrity Protection off, so the app's permissions are written
// where macOS keeps a person's answers (the TCC databases: the microphone and "System Audio Recording Only", for this
// build's own signature), and the runner's bash and osascript may already press keys.
//
// The call: soak-audio.mjs's minute of two voices taking turns, played over and over with afplay into BlackHole (a
// virtual sound card, installed by the workflow), which is made the default output and input, so the app hears it on
// both sides: the computer's sound through its Core Audio tap (audio/platform/macos.rs) and the microphone. The app is
// signed in against the stand-in server on 127.0.0.1 (soak-stand-in.mjs), with a throwaway device token in a throwaway
// keychain made the default for the run (the token never printed or written to a file); settings.json says each call is
// transcribed when it ends, with live captions off.
//
// The recording starts as a person starts one, with the shortcut Control+Option+Command+R (Start or stop recording),
// and stops with it again. Every minute, one row of soak.csv: the app's physical footprint (what Activity Monitor
// shows), resident memory, open files, threads and CPU; the same for the WebKit processes that draw its windows, and the
// footprint of each of them by its kind (a page, the drawing, the network); how
// far mic.wav and system.wav have grown and how loud their last 10 s are. Then the recording is finished, uploaded,
// put together and checked as on Windows, and the same bounds decide: footprint growth after the warm-up, open files,
// files that grow and hold sound, no crash or refused upload, and the right length. What it finds goes to --out, never
// any audio. CI only: it changes the runner's keychain list, permissions and sound devices.
// --calls 50: 49 short calls (--call-seconds, 20) come first, one after the other in the same run of the app. Each has to start,
// end and be sent, and what the app and its windows hold every fifth call is measured with the same bounds.
//   node desktop/scripts/soak-mac.mjs --app EchoLedger.app [--minutes 60] [--calls 1] [--out dir] [--identifier com.echoledger.desktop]
// --steady yes: one tone without a pause instead of the two voices, from a player that goes before the other programs, so that a
// hole in the recording is no hole of the sound (madad-real-window/call.mjs, "full").
// --light yes: nothing looks into the app while it records, so its open files and threads are not counted. Its footprint is: that look
// holds nothing still.
// --question own: the app was never allowed anything, so macOS asks the person at its first recording. --question other: macOS asks about
// another program at that moment. Nobody answers for a while, and then somebody says yes: startBehind() says what has to happen.
// --app-env NAME=VALUE: the app starts with it (a pretended fault that only EchoLedger Test knows).
// Plain Node, no packages.
import { execFileSync, spawn, spawnSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import { appendFileSync, closeSync, copyFileSync, existsSync, fstatSync, mkdirSync, openSync, readFileSync, readSync, readdirSync, rmSync, statSync, writeFileSync } from "node:fs";
import { homedir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { footprints, grown, LOOK, ofWebKit, together } from "./madad-real-window/memory-mac.mjs";
import { allow } from "./madad-real-window/permissions-mac.mjs";
import { makeTapLook, opened, questions, sayYes as allowIt, whereItStands } from "./madad-real-window/tap-look.mjs";
import { afterYes, soundAfter, tooLittle } from "./madad-real-window/verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const options = { minutes: "60", warmup: "10", "app-growth-mb": "48", "webview-growth-mb": "96", "file-growth": "300", "length-tolerance-s": "10", calls: "1", "call-seconds": "20" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];

if (process.platform !== "darwin" || process.env.GITHUB_ACTIONS !== "true" || !process.env.RUNNER_TEMP) {
  console.error("soak-mac.mjs runs on a GitHub macOS runner only: it changes the keychain list, permissions and sound devices.");
  process.exit(2);
}
const temp = process.env.RUNNER_TEMP;
const out = resolve(options.out ?? join(temp, "soak"));
const work = join(temp, "soak-work"); // the call's sound, the uploaded file, the keychain: never kept
mkdirSync(out, { recursive: true });
mkdirSync(work, { recursive: true });
const app = resolve(options.app ?? "");
const minutes = Number(options.minutes);
const calls = Number(options.calls);
let warmup = Number(options.warmup);
if (warmup > Math.floor(minutes / 3)) warmup = Math.max(1, Math.floor(minutes / 3));
const bounds = {
  app: Number(options["app-growth-mb"]), webview: Number(options["webview-growth-mb"]),
  files: Number(options["file-growth"]), length: Number(options["length-tolerance-s"]),
};

const failures = [];
const notes = [];
const facts = { minutes, warmup, calls: 0 };
const rows = [];
const say = (text) => console.log(`[${new Date().toISOString().slice(11, 19)}] ${text}`);
const fail = (text) => { failures.push(text); console.log(`::error title=Soak test (macOS)::${text}`); };
const note = (text) => { notes.push(text); console.log(`::warning title=Soak test (macOS)::${text}`); };
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const run = (file, args, opts = {}) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"], ...opts });
const tryRun = (file, args, opts) => { try { return run(file, args, opts); } catch { return ""; } };
const mb = (bytes) => Math.round((bytes / 1048576) * 10) / 10;

const requestsLog = join(out, "requests.jsonl");
const uploadsLog = join(out, "uploads.jsonl");
const csv = join(out, "soak.csv");
// --captions yes: with live captions, made up by the stand-in server (madad-window/captions.mjs).
const captionsLog = options.captions === "yes" ? join(out, "captions.jsonl") : null;
// --person <name>: before the yes, this one of docs/api-samples/clients.json is picked in the call window.
const person = options.person ?? null;
const appOut = join(out, "app-out.txt");
const appErr = join(out, "app-err.txt");
/** The same with the time of each line in front, only where a question of macOS stands. */
const appLines = join(out, "app-lines.txt");
// --identifier: another build of the app, EchoLedger Test, which keeps its sign-in and its data under a name of its own.
const identifier = options.identifier ?? "com.echoledger.desktop";
const dataDir = join(homedir(), "Library", "Application Support", identifier);
const recordingsDir = join(dataDir, "recordings");
const keychain = join(work, "soak.keychain-db");
const keychainPassword = randomBytes(16).toString("hex");

/** The stand-in's requests so far. */
const requests = () => (existsSync(requestsLog) ? readFileSync(requestsLog, "utf8").split("\n").filter(Boolean).map((line) => { try { return JSON.parse(line); } catch { return null; } }).filter((r) => r?.method) : []);
/** A file's size, or -1. */
const size = (path) => { try { return statSync(path).size; } catch { return -1; } };
/** Seconds of 16 kHz mono 16-bit audio in a WAV of this size. */
const seconds = (bytes) => (bytes < 44 ? 0 : Math.round(((bytes - 44) / 32000) * 10) / 10);
/** The level, in dB below full scale, of the last `secs` of a 16-bit mono WAV still being written; -120 for silence. */
function level(path, secs = 10) {
  let fd;
  try {
    fd = openSync(path, "r");
    const length = fstatSync(fd).size;
    let from = Math.max(44, length - 32000 * secs);
    from -= (from - 44) % 2;
    const bytes = Buffer.alloc(length - from);
    const read = readSync(fd, bytes, 0, bytes.length, from);
    let sum = 0;
    const count = Math.floor(read / 2);
    for (let i = 0; i < count; i += 1) { const v = bytes.readInt16LE(i * 2) / 32768; sum += v * v; }
    return count && sum ? Math.round(10 * Math.log10(sum / count) * 10) / 10 : -120;
  } catch {
    return -120;
  } finally {
    if (fd !== undefined) closeSync(fd);
  }
}
/** CPU seconds from ps's TIME ([[dd-]hh:]mm:ss.ss). */
const cpuSeconds = (time) => time.split(/[-:]/).map(Number).reduceRight((sum, v, i, all) => sum + v * [1, 60, 3600, 86400][all.length - 1 - i], 0);
/** pid, resident bytes and CPU seconds of each process, by pid. */
function processes() {
  const found = new Map();
  for (const line of tryRun("ps", ["-A", "-o", "pid=,rss=,time=,comm="]).split("\n")) {
    const m = line.trim().match(/^(\d+)\s+(\d+)\s+(\S+)\s+(.*)$/);
    if (m) found.set(Number(m[1]), { pid: Number(m[1]), rss: Number(m[2]) * 1024, cpu: cpuSeconds(m[3]), comm: m[4] });
  }
  return found;
}
const threads = (pid) => Math.max(0, tryRun("ps", ["-M", "-p", String(pid)]).split("\n").filter(Boolean).length - 1);
const openFiles = (pid) => Math.max(0, tryRun("sudo", ["-n", "lsof", "-n", "-P", "-p", String(pid)]).split("\n").filter(Boolean).length - 1);
/** A least-squares slope, per hour, of the values against their minutes. */
function slope(points) {
  if (points.length < 2) return 0;
  const mx = points.reduce((s, p) => s + p.x, 0) / points.length;
  const my = points.reduce((s, p) => s + p.y, 0) / points.length;
  let num = 0, den = 0;
  for (const p of points) { num += (p.x - mx) * (p.y - my); den += (p.x - mx) ** 2; }
  return den ? Math.round((num / den) * 60 * 10) / 10 : 0;
}

let appPid = null;
let last = null;
/** One row: the app, the WebKit processes, the two files. */
function sample(minute, phase, folder) {
  const now = Date.now();
  const { all, measured } = together(processes, () => footprints(tryRun(...LOOK)));
  const me = all.get(appPid);
  const webkit = [...all.values()].filter((p) => p.comm.includes("com.apple.WebKit"));
  const pages = ofWebKit(webkit, measured);
  const appFootprint = me ? measured.get(appPid) ?? null : null;
  const wall = last ? (now - last.at) / 1000 : 0;
  const appCpu = me?.cpu ?? 0;
  const webkitCpu = webkit.reduce((s, p) => s + p.cpu, 0);
  // The looks before this may take twenty seconds, and not the same each time.
  const readAt = Date.now();
  const mic = folder ? size(join(folder, "mic.wav")) : -1;
  const system = folder ? size(join(folder, "system.wav")) : -1;
  const seen = requests();
  const row = {
    minute, phase, at_utc: new Date(now).toISOString().slice(0, 19) + "Z",
    app_footprint_mb: appFootprint === null ? "" : mb(appFootprint),
    app_resident_mb: me ? mb(me.rss) : "",
    app_open_files: me && options.light !== "yes" ? openFiles(appPid) : "",
    app_threads: me && options.light !== "yes" ? threads(appPid) : "",
    app_cpu_pct: wall > 0 ? Math.round(((appCpu - last.appCpu) / wall) * 1000) / 10 : "",
    webview_processes: webkit.length,
    webview_footprint_mb: pages.footprint ?? "",
    webview_resident_mb: pages.resident,
    webview_cpu_pct: wall > 0 ? Math.round((Math.max(0, webkitCpu - last.webkitCpu) / wall) * 1000) / 10 : "",
    mic_wav_bytes: mic, system_wav_bytes: system, mic_seconds: seconds(mic), system_seconds: seconds(system),
    mic_db: folder ? level(join(folder, "mic.wav")) : "", system_db: folder ? level(join(folder, "system.wav")) : "",
    requests: seen.length, server_errors: seen.filter((r) => r.status >= 500).length, webview_each: pages.each,
  };
  last = { at: now, readAt, appCpu, webkitCpu };
  if (!rows.length) writeFileSync(csv, `${Object.keys(row).join(",")}\n`);
  appendFileSync(csv, `${Object.values(row).join(",")}\n`);
  rows.push(row);
  say(`minute ${String(minute).padStart(3)} ${phase}: app ${row.app_footprint_mb} MB footprint, ${row.app_open_files} files, ${row.app_cpu_pct}% CPU; WebKit ${row.webview_footprint_mb} MB in ${row.webview_processes} processes (${row.webview_each}); mic ${row.mic_seconds} s (${row.mic_db} dB), system ${row.system_seconds} s (${row.system_db} dB)`);
  return row;
}
const alive = () => appPid !== null && spawnSync("kill", ["-0", String(appPid)]).status === 0;
/** The recordings' own folders, and what of them has reached the stand-in. */
const recordings = () => (existsSync(recordingsDir) ? readdirSync(recordingsDir) : []);
const sent = () => (existsSync(uploadsLog) ? readFileSync(uploadsLog, "utf8").split("\n").filter(Boolean).map((l) => JSON.parse(l)) : []).filter((u) => u.role === "primary");
const pressShortcut = () => tryRun("osascript", ["-e", 'tell application "System Events" to key code 15 using {control down, option down, command down}']);

/** How often the app said that a recording waits for everybody's yes: the call window came with its question (only where that window is on). */
const waitsForYes = () => (existsSync(appErr) ? readFileSync(appErr, "utf8").split("asks first whether everybody said yes").length - 1 : 0);
const pick = () => tryRun("osascript", ["-l", "JavaScript", join(here, "madad-real-window", "pick-mac.js"), String(appPid), person]).trim() || "the window could not be read";
const sayYes = () => tryRun("osascript", ["-l", "JavaScript", join(here, "madad-real-window", "say-yes-mac.js"), String(appPid)]).trim();

/** Starts a recording as a person starts one: its folder, once its sound is being written, or null. */
async function start() {
  const before = new Set(recordings());
  const asked = waitsForYes();
  let answered = false;
  for (const attempt of [1, 2]) {
    pressShortcut();
    for (let waited = 0; waited < 20000; waited += 250) {
      const fresh = recordings().find((name) => !before.has(name) && existsSync(join(recordingsDir, name, "mic.wav")));
      if (fresh) return join(recordingsDir, fresh);
      if (!answered && waited % 1000 === 0 && waitsForYes() > asked) {
        // Whoever is not picked before the yes is not picked: the recording goes on and says so.
        if (person && !facts.person) {
          facts.person = pick();
          say(`Who the call is with, ${person}: ${facts.person}.`);
        }
        answered = sayYes() === "pressed";
        if (answered) say("The call window asked whether everybody said yes: pressed.");
      }
      await sleep(250);
    }
    note(`Control+Option+Command+R (try ${attempt}) started no recording within 20 s.`);
    // Beside the app's log: where it stands, and what macOS asked or said meanwhile.
    if (attempt === 1) whereItStands(join(out, "stood"), [appPid]);
  }
  return null;
}

/** When this recording began: with its sound file. */
const beganAt = (folder) => statSync(join(folder, "mic.wav")).birthtimeMs;

/** What the app wrote so far of recordings that did not begin. */
const refusals = () => (existsSync(appErr) ? readFileSync(appErr, "utf8").split("\n").filter((line) => line.includes("did not start:")) : []);

/** One press for a recording, and "Everybody said yes" where the call window asks for that. */
async function press() {
  if (sayYes() === "pressed") return;
  const asked = waitsForYes();
  pressShortcut();
  for (let waited = 0; waited < 10_000 && !(waitsForYes() > asked && sayYes() === "pressed"); waited += 500) await sleep(500);
}

/**
 * The first recording while a question of macOS stands on the screen. What was seen goes into `facts.question`, and verdict.mjs, `question`,
 * judges it. The recording's folder, when one began by itself; null: it has to be started like any other.
 */
async function startBehind(kind) {
  const found = { kind, stands: 0, looks: 0, silent: 0, slowest: 0, told: [], began: null, yes: [], yesAt: [], after: null, hears: null };
  facts.question = found;
  const before = new Set(recordings());
  const fresh = () => recordings().find((name) => !before.has(name) && existsSync(join(recordingsDir, name, "mic.wav")));
  /** Looks for `long` whether the app still answers: one whose main thread waits for the sound lists no windows. */
  const watch = async (long, until = () => false) => {
    const from = Date.now();
    while (Date.now() - from < long && alive() && !until()) {
      const at = Date.now();
      const said = spawnSync("osascript", ["-e", `tell application "System Events" to count windows of (first process whose unix id is ${appPid})`], { timeout: 15_000 });
      found.looks += 1;
      if (said.status !== 0) found.silent += 1;
      found.slowest = Math.max(found.slowest, Date.now() - at);
      found.stands = Math.max(found.stands, questions());
      if (found.began === null && fresh()) found.began = at - pressedAt;
      await sleep(500);
    }
    return Date.now() - from;
  };
  /** Says yes. The time is that before the press: what the press takes counts as the app's. */
  const answer = () => { found.yesAt.push(Date.now()); found.yes.push(allowIt()); };
  let pressedAt = Date.now();
  if (kind === "other") {
    const none = join(work, "no-orders.txt");
    writeFileSync(none, "");
    const asks = opened(makeTapLook(work, { allowed: false, name: "TapAsks" }).app, [none, "900", "app"], join(out, "asks.jsonl"), (line) => { found.hears = Boolean(line.blocks); });
    await watch(8_000);
    if (!found.stands) { asks.end(); return null; }
    // Two presses: the second one must not hang behind the first.
    for (let i = 0; i < 2 && found.began === null; i += 1) {
      const told = refusals().length;
      await press();
      pressedAt = Date.now();
      await watch(30_000, () => refusals().length > told || Boolean(fresh()));
      if (refusals().length > told) found.told.push({ after: Date.now() - pressedAt, words: refusals().at(-1).replace(/^.*did not start: /, "") });
    }
    whereItStands(join(out, "question"), [appPid]);
    // macOS asks that program twice, for the microphone and then for the computer's sound, seconds later. While the second question stands no
    // program gets the computer's sound, and when a program is ended with its question open, others may wait for minutes. So all of them are answered,
    // until that program hears.
    for (let waited = 0; waited < 40_000 && !found.hears; waited += 500) {
      if (questions()) { answer(); await sleep(1_000); }
      await sleep(500);
    }
    await sleep(5_000);
    asks.end();
    return found.began === null ? null : join(recordingsDir, fresh());
  }
  await press();
  pressedAt = Date.now();
  // One for the microphone and one for the computer's sound. Each waits for twenty seconds.
  for (let i = 0; i < 3; i += 1) {
    await watch(i ? 8_000 : 15_000, () => questions() > 0);
    if (!questions()) break;
    await watch(20_000);
    answer();
    await sleep(1_000);
  }
  whereItStands(join(out, "question"), [appPid]);
  await watch(15_000, () => Boolean(fresh()));
  found.told = refusals().map((line) => ({ words: line.replace(/^.*did not start: /, "") }));
  if (!fresh()) return null;
  found.after = afterYes(beganAt(join(recordingsDir, fresh())), found.yesAt);
  return join(recordingsDir, fresh());
}

let server = null;
let player = null;
let clock = null;
let keychainsBefore = [];
let defaultBefore = "";
try {
  if (!existsSync(join(app, "Contents", "Info.plist"))) throw new Error(`No app at ${app}.`);
  const executable = run("/usr/libexec/PlistBuddy", ["-c", "Print :CFBundleExecutable", join(app, "Contents", "Info.plist")]).trim();
  const version = run("/usr/libexec/PlistBuddy", ["-c", "Print :CFBundleShortVersionString", join(app, "Contents", "Info.plist")]).trim();
  const binary = join(app, "Contents", "MacOS", executable);
  if (!run("lipo", ["-archs", binary]).includes("arm64")) throw new Error("The app is not built for Apple silicon.");
  facts.app = `${executable} ${version}`;
  facts.macos = `${run("sw_vers", ["-productVersion"]).trim()} (${run("uname", ["-m"]).trim()})`;
  say(`App: ${app} (${version}) on macOS ${facts.macos}`);

  // ---- Sound: BlackHole as the default output and input -----------------------------------------------------------------
  for (const kind of ["output", "system", "input"]) run("SwitchAudioSource", ["-t", kind, "-s", "BlackHole 2ch"]);
  say(`Default devices: output ${run("SwitchAudioSource", ["-c", "-t", "output"]).trim()}, input ${run("SwitchAudioSource", ["-c", "-t", "input"]).trim()}`);

  // ---- The app's permissions, as a person's yes leaves them, for this build's signature ----------------------------------
  const requirement = run("codesign", ["-d", "-r-", app], { stdio: ["ignore", "pipe", "pipe"] }).match(/designated => (.*)/)?.[1];
  if (!requirement) throw new Error("The app has no designated requirement (codesign -d -r-).");
  const blob = join(work, "requirement.bin");
  run("csreq", ["-r-", "-b", blob], { input: requirement, stdio: ["pipe", "pipe", "pipe"] });
  if (options.question === "own") say(`No permission is written for ${identifier}: macOS asks for it.`);
  else {
    allow(identifier, readFileSync(blob).toString("hex"));
    say(`Permissions written for ${identifier} (${requirement.slice(0, 80)}…): microphone, system audio.`);
  }

  // ---- The stand-in server and the signed-in device ---------------------------------------------------------------------
  const token = randomBytes(24).toString("hex");
  console.log(`::add-mask::${token}`);
  for (const file of [requestsLog, uploadsLog, csv, captionsLog].filter(Boolean)) rmSync(file, { force: true });
  const ready = join(work, "ready.json");
  rmSync(ready, { force: true });
  server = spawn(process.execPath, [join(here, "soak-stand-in.mjs"), "--samples", resolve(here, "..", "..", "docs", "api-samples"),
    "--log", requestsLog, "--ready", ready, "--files", join(work, "uploads"), "--summary", uploadsLog, ...(captionsLog ? ["--captions", captionsLog] : [])], { env: { ...process.env, SOAK_TOKEN: token }, stdio: "ignore" });
  for (let waited = 0; !existsSync(ready); waited += 200) {
    if (server.exitCode !== null) throw new Error(`The stand-in server stopped: ${existsSync(requestsLog) ? readFileSync(requestsLog, "utf8") : ""}`);
    if (waited > 30000) throw new Error("The stand-in server did not start within 30 s.");
    await sleep(200);
  }
  const serverUrl = `http://127.0.0.1:${JSON.parse(readFileSync(ready, "utf8")).port}`;
  say(`Stand-in server: ${serverUrl}`);

  // A throwaway keychain as the default for this run (the keychain the app uses), holding the device token.
  keychainsBefore = run("security", ["list-keychains", "-d", "user"]).split("\n").map((l) => l.trim().replace(/^"|"$/g, "")).filter(Boolean);
  defaultBefore = run("security", ["default-keychain", "-d", "user"]).trim().replace(/^"|"$/g, "");
  rmSync(keychain, { force: true });
  run("security", ["create-keychain", "-p", keychainPassword, keychain]);
  run("security", ["set-keychain-settings", keychain]);
  run("security", ["unlock-keychain", "-p", keychainPassword, keychain]);
  run("security", ["list-keychains", "-d", "user", "-s", keychain, ...keychainsBefore]);
  run("security", ["default-keychain", "-d", "user", "-s", keychain]);
  run("security", ["add-generic-password", "-s", identifier, "-a", "device-token", "-w", token, "-A", keychain]);
  say("Device token in a throwaway default keychain.");

  mkdirSync(dataDir, { recursive: true });
  writeFileSync(join(dataDir, "settings.json"), JSON.stringify({
    serverUrl, pins: [], deviceId: "01soakwindowsrunner00000", deviceName: "macOS runner", signInId: crypto.randomUUID(),
    onboardingDone: true, consentAcknowledged: true, closeTipShown: true, trayTipShown: true, shareNotice: false,
    privateCallsMigrated: true, privateCallsNotice: false, afterCall: "always_transcribe", afterCallNotice: false,
    captionsOnRecord: Boolean(captionsLog), skipCallsShorterThanS: 0, autoMode: false, askUnknownApps: false, autostart: false,
    appLock: false, screenMoments: false, sendDiagnostics: false, activityNotifications: false,
  }, null, 2));

  // ---- The call, played over and over -----------------------------------------------------------------------------------
  const call = join(work, "call.wav");
  if (options.steady === "yes") run(process.execPath, [join(here, "madad-real-window", "steady.mjs"), call, String((minutes + 8) * 60)]);
  // One file for the whole recording: a player that begins anew each minute heals a broken tap, and a real call has no such moment.
  else run(process.execPath, [join(here, "soak-audio.mjs"), call, String(minutes + 8)]);
  player = spawn("sh", ["-c", 'while :; do afplay "$1" || exit 1; done', "sh", call], { stdio: "ignore", detached: true });
  await sleep(2000);
  if (player.exitCode !== null) throw new Error("The call sound stopped playing at once.");
  // The app's lines have no times: here they get one, to compare with what macOS says.
  if (options.question) {
    writeFileSync(appErr, "");
    clock = spawn("sh", ["-c", 'tail -n +1 -F "$1" | perl -MTime::HiRes=time -MPOSIX=strftime -ne \'$| = 1; my $t = time; printf "%d %s %s", $t * 1000, strftime("%H:%M:%S", gmtime $t), $_\' > "$2"', "sh", appErr, appLines], { stdio: "ignore", detached: true });
  }
  if (options.steady === "yes") run("sudo", ["-n", "renice", "-n", "-20", "-p", run("pgrep", ["-x", "afplay"]).trim()]);

  // ---- The app (opened as a person opens it, so the permissions are its own), and the recording ---------------------------
  run("open", ["-n", ...(options["app-env"] ? ["--env", options["app-env"]] : []), "--stdout", appOut, "--stderr", appErr, app]);
  for (let waited = 0; appPid === null; waited += 500) {
    const pid = tryRun("pgrep", ["-f", `${app}/Contents/MacOS/`]).split("\n").filter(Boolean)[0];
    if (pid) appPid = Number(pid);
    else if (waited > 30000) throw new Error("The app did not start within 30 s.");
    else await sleep(500);
  }
  for (let waited = 0; !requests().some((r) => r.path === "/api/config" && r.status === 200); waited += 500) {
    if (!alive()) throw new Error("The app stopped before it asked the server anything.");
    if (waited > 120000) throw new Error("The app did not ask the stand-in for its config within 120 s.");
    await sleep(500);
  }
  say(`The app (pid ${appPid}) is signed in to the stand-in.`);
  await sleep(15000);
  sample(0, "before", null);

  // ---- --calls: the short ones, one after the other in this run of the app -----------------------------------------------
  for (let call = 1; call < calls; call += 1) {
    const already = sent().length;
    const name = `call ${call} of ${calls}`;
    say(`Now ${name} starts.`);
    if (!(await start())) throw new Error(`No recording started in ${name}.`);
    await sleep(Number(options["call-seconds"]) * 1000);
    pressShortcut();
    say(`Now ${name} ended.`);
    for (let waited = 0; waited < 60000 && sent().length <= already && alive(); waited += 500) await sleep(500);
    if (!alive()) throw new Error(`The app stopped in ${name}.`);
    if (sent().length <= already) throw new Error(`The recording of ${name} was not sent within 60 s of its end.`);
    if (!sent().at(-1).ok) fail(`The file of ${name} does not match what the app declared.`);
    facts.calls = call;
    if (call % 5 === 0) sample(call, "short call", null);
  }

  const already = sent().length;
  const folder = (options.question ? await startBehind(options.question) : null) ?? (await start());
  const startedAt = Date.now();
  if (options.question && folder) facts.began = new Date(beganAt(folder)).toISOString();
  if (!folder) throw new Error(`No recording started. The app said: ${tryRun("tail", ["-15", appErr]).split("\n").join(" | ")}`);
  await sleep(2000);
  if (!existsSync(join(folder, "system.wav"))) fail("The recording has no system.wav: it is not a two-sided call recording.");
  say(`Recording in ${folder}`);

  // ---- Every minute -------------------------------------------------------------------------------------------------------
  let micBefore = 0;
  let systemBefore = 0;
  // While a question of macOS stood, it recorded before this script could go on.
  const recordsSince = options.question ? beganAt(folder) : startedAt;
  let readBefore = recordsSince;
  for (let minute = 1; minute <= minutes; minute += 1) {
    while (Date.now() < startedAt + 60000 * minute && alive()) await sleep(Math.min(1000, Math.max(10, startedAt + 60000 * minute - Date.now())));
    if (!alive()) { fail(`The app stopped during minute ${minute}.`); break; }
    if (player.exitCode !== null) fail(`The call sound stopped playing during minute ${minute}.`);
    const row = sample(minute, "recording", folder);
    const between = Math.round((last.readAt - readBefore) / 100) / 10;
    for (const [side, grew] of [["mic", row.mic_seconds - micBefore], ["system", row.system_seconds - systemBefore]]) {
      if (tooLittle(grew, between)) fail(`${side}.wav grew ${Math.round(grew * 10) / 10} s of ${between} s in minute ${minute}.`);
    }
    if (row.mic_db < -50) fail(`The microphone side was silent in minute ${minute} (${row.mic_db} dB over the last 10 s).`);
    if (row.system_db < -50) fail(`The computer's-sound side was silent in minute ${minute} (${row.system_db} dB over the last 10 s).`);
    micBefore = row.mic_seconds;
    systemBefore = row.system_seconds;
    readBefore = last.readAt;
  }
  if (options.question) {
    whereItStands(join(out, "after"), [appPid], 40_000);
    if (options.question === "own") facts.question.sound = soundAfter(readFileSync(appLines, "utf8"), facts.question.yesAt);
  }

  // ---- Stopped as it was started, finished, uploaded --------------------------------------------------------------------
  if (alive()) {
    pressShortcut();
    const stoppedAt = Date.now();
    facts.recordedSeconds = Math.round((stoppedAt - recordsSince) / 100) / 10;
    say(`Stopped after ${facts.recordedSeconds} s.`);
    let done = null;
    for (let waited = 0; waited < 15 * 60000 && !done; waited += 1000) {
      done = sent().slice(already).pop() ?? null;
      if (!done) {
        if (!alive()) { fail("The app stopped while finishing the recording."); break; }
        await sleep(1000);
      }
    }
    if (!done) fail(`No upload reached the stand-in within 15 minutes of the stop. The app said: ${tryRun("tail", ["-15", appErr]).split("\n").join(" | ")}`);
    else {
      facts.calls += 1;
      facts.uploadedAfterSeconds = Math.round((Date.now() - stoppedAt) / 100) / 10;
      facts.upload = `${done.mime}, ${done.chunks} chunks, ${mb(done.size)} MB, declared ${done.declared_duration_ms} ms, ${done.channels} channels`;
      say(`Uploaded: ${facts.upload}`);
      if (!done.ok) fail(`The uploaded file does not match what the app declared (size ${done.size} of ${done.declared_size}, SHA-256 ${done.sha256} of ${done.declared_sha256}).`);
      if (!/ogg|opus/.test(done.mime)) note(`The recording was kept as ${done.mime}, not Ogg Opus (the encoder's fallback).`);
      if (done.channels !== 2) fail(`The upload has ${done.channels} channel(s), not the call's two.`);
      const declared = Number(done.declared_duration_ms) / 1000;
      facts.declaredSeconds = declared;
      if (Math.abs(declared - facts.recordedSeconds) > bounds.length) fail(`The recording says it is ${declared} s long; it recorded for ${facts.recordedSeconds} s.`);
      if (/ogg|opus/.test(done.mime)) {
        const check = spawnSync(process.execPath, [join(here, "ogg-check.mjs"), done.file], { encoding: "utf8" });
        writeFileSync(join(out, "ogg-check.json"), check.stdout);
        const ogg = JSON.parse(check.stdout);
        facts.oggSeconds = Math.round(ogg.durationMs / 100) / 10;
        facts.oggPages = ogg.pages;
        for (const problem of ogg.problems) fail(`The uploaded Ogg file: ${problem}`);
        if (ogg.channels !== 2) fail(`The Ogg file has ${ogg.channels} channel(s), not two.`);
        if (Math.abs(ogg.durationMs / 1000 - declared) > 2) fail(`The Ogg file plays ${facts.oggSeconds} s; the app declared ${declared} s.`);
        if (Math.abs(ogg.durationMs / 1000 - facts.recordedSeconds) > bounds.length) fail(`The Ogg file plays ${facts.oggSeconds} s; it recorded for ${facts.recordedSeconds} s.`);
        say(`Ogg check: ${facts.oggSeconds} s, ${ogg.pages} pages, ${ogg.problems.length} problems.`);
      }
    }
    if (alive()) {
      await sleep(60000);
      // The lines of the call follow the recording and its captions.
      for (let waited = 0; captionsLog && waited < 180000 && !/"lines":/.test(existsSync(captionsLog) ? readFileSync(captionsLog, "utf8") : ""); waited += 1000) await sleep(1000);
      sample(minutes + 1, "after", null);
    }
  }

  // ---- What the short calls say, from the fifth on ---------------------------------------------------------------------------
  // In a light run nobody counts the open files and the threads. Memory that nobody measured is red in each run.
  const isCounted = (column) => options.light !== "yes" || !["app_open_files", "app_threads"].includes(column);
  const short = rows.filter((r) => r.phase === "short call");
  if (short.length >= 2) {
    facts.growthOverCalls = {};
    for (const [what, column, bound] of [["app", "app_footprint_mb", bounds.app], ["WebKit", "webview_footprint_mb", bounds.webview], ["app open files", "app_open_files", bounds.files]].filter(([, column]) => isCounted(column))) {
      const { from, to, change, wrong } = grown(short, column, bound);
      facts.growthOverCalls[what] = `${from} -> ${to} (change ${change} from call ${short[0].minute} to call ${short.at(-1).minute}; bound ${bound})`;
      if (wrong === "not measured") fail(`${what}: nobody measured it at call ${short[0].minute} or at call ${short.at(-1).minute}, so nobody knows whether it grew.`);
      if (wrong === "grew") fail(`${what} grew ${change} from call ${short[0].minute} to call ${short.at(-1).minute} (bound ${bound}).`);
    }
  }

  // ---- What the minutes say -------------------------------------------------------------------------------------------------
  const recorded = rows.filter((r) => r.phase === "recording");
  const settled = recorded.filter((r) => r.minute >= warmup);
  if (settled.length >= 2) {
    const first = settled[0];
    const end = settled[settled.length - 1];
    facts.growth = {};
    const measures = [
      { name: "app footprint", column: "app_footprint_mb", bound: bounds.app, unit: "MB" },
      { name: "WebKit footprint", column: "webview_footprint_mb", bound: bounds.webview, unit: "MB" },
      // With what was given back and nobody else has wanted yet: it is said, and decides nothing (madad-real-window/memory-mac.mjs).
      { name: "app resident memory", column: "app_resident_mb", bound: null, unit: "MB" },
      { name: "WebKit resident memory", column: "webview_resident_mb", bound: null, unit: "MB" },
      { name: "app open files", column: "app_open_files", bound: bounds.files, unit: "" },
      { name: "app threads", column: "app_threads", bound: null, unit: "" },
    ];
    for (const m of measures.filter(({ column }) => isCounted(column))) {
      const { change, wrong } = grown(settled, m.column, m.bound);
      const trend = slope(settled.filter((r) => r[m.column] !== "").map((r) => ({ x: r.minute, y: Number(r[m.column]) })));
      const peak = Math.max(...recorded.map((r) => Number(r[m.column]) || 0));
      facts.growth[m.name] = `${first[m.column]} -> ${end[m.column]} ${m.unit} (change ${change}, trend ${trend}/h, peak ${peak}${m.bound === null ? "" : `; bound ${m.bound}`})`;
      if (wrong === "not measured") fail(`${m.name}: nobody measured it at minute ${first.minute} or at minute ${end.minute}, so nobody knows whether it grew.`);
      if (wrong === "grew") fail(`${m.name} grew ${change} ${m.unit} from minute ${warmup} to minute ${end.minute} (bound ${m.bound}); trend ${trend} per hour.${m.column.startsWith("webview") ? ` WebKit processes on the whole machine, other programs' too: ${first.webview_processes} -> ${end.webview_processes}. In MB each: ${first.webview_each} -> ${end.webview_each}.` : ""}`);
    }
    const mean = (column) => {
      const known = recorded.filter((r) => r[column] !== "");
      return Math.round((known.reduce((s, r) => s + Number(r[column]), 0) / Math.max(1, known.length)) * 10) / 10;
    };
    facts.appCpuPct = `mean ${mean("app_cpu_pct")}, max ${Math.max(...recorded.map((r) => Number(r.app_cpu_pct) || 0))} (100 = one core)`;
    facts.webviewCpuPct = `mean ${mean("webview_cpu_pct")}, max ${Math.max(...recorded.map((r) => Number(r.webview_cpu_pct) || 0))}`;
  } else if (!failures.length) fail("Too few minutes were recorded to tell memory growth.");

  // ---- Errors -----------------------------------------------------------------------------------------------------------------
  const said = [appErr, appOut].filter(existsSync).flatMap((f) => readFileSync(f, "utf8").split("\n"));
  for (const line of said.filter((l) => /panicked/.test(l)).slice(0, 5)) fail(`The app panicked: ${line}`);
  const errorLines = said.filter((l) => /\b(error|failed|failure)\b/i.test(l) && !/panicked/.test(l));
  facts.appErrorLines = errorLines.length;
  for (const line of [...new Set(errorLines)].slice(0, 10)) note(`The app said: ${line}`);
  const reports = join(homedir(), "Library", "Logs", "DiagnosticReports");
  const crashes = existsSync(reports) ? readdirSync(reports).filter((f) => f.startsWith(executable) && statSync(join(reports, f)).mtimeMs > startedAt - 600000) : [];
  if (crashes.length) fail(`The app left ${crashes.length} crash report(s): ${crashes.join(", ")}.`);
  const seen = requests();
  for (const r of seen.filter((x) => x.status >= 500)) fail(`The stand-in answered ${r.method} ${r.path} with ${r.status}: ${r.error}`);
  const uploadPaths = /^\/api\/sessions$|^\/api\/sessions\/[^/]+\/finish$|^\/api\/recordings\/[^/]+\/(chunks|complete)$/;
  for (const r of seen.filter((x) => x.method === "POST" && uploadPaths.test(x.path) && x.status >= 400)) fail(`An upload request was refused: ${r.method} ${r.path} ${r.status}.`);
  const refused = [...new Set(seen.filter((r) => r.status === 401).map((r) => r.path))];
  if (refused.length) fail(`The stand-in refused the app's token for: ${refused.join(", ")}`);
  const missing = {};
  for (const r of seen.filter((x) => x.status === 404)) { const key = `${r.method} ${r.path.replace(/\/[0-9a-z]{26}(?=\/|$)/g, "/{id}")}`; missing[key] = (missing[key] ?? 0) + 1; }
  facts.notAnswered = Object.entries(missing).map(([k, n]) => `${k} x${n}`);
  facts.requests = seen.length;
  const starts = join(dataDir, "recording-starts.log");
  if (existsSync(starts)) copyFileSync(starts, join(out, "recording-starts.log"));
} catch (error) {
  fail(error?.message ?? String(error));
  console.log(error?.stack ?? "");
} finally {
  if (alive()) { tryRun("kill", [String(appPid)]); await sleep(3000); tryRun("kill", ["-9", String(appPid)]); }
  if (player && player.exitCode === null) { try { process.kill(-player.pid); } catch { /* already gone */ } }
  tryRun("pkill", ["-x", "afplay"]);
  if (clock) { try { process.kill(-clock.pid); } catch { /* already gone */ } }
  if (server && server.exitCode === null) server.kill();
  if (keychainsBefore.length) tryRun("security", ["list-keychains", "-d", "user", "-s", ...keychainsBefore]);
  if (defaultBefore) tryRun("security", ["default-keychain", "-d", "user", "-s", defaultBefore]);
  tryRun("security", ["delete-keychain", keychain]);
  // No audio leaves the runner: never anything but logs, the CSV and the summary in --out.
  for (const name of readdirSync(out)) if (/\.(wav|ogg|flac|opus)$|\.part\d+$/.test(name)) rmSync(join(out, name), { force: true });
}

// ---- The summary --------------------------------------------------------------------------------------------------------------
const passed = failures.length === 0;
Object.assign(facts, {
  result: passed ? "pass" : "fail", failures, notes,
  bounds: `after minute ${warmup}: app footprint < ${bounds.app} MB, WebKit < ${bounds.webview} MB, open files < ${bounds.files}; length within ${bounds.length} s`,
});
writeFileSync(join(out, "summary.json"), JSON.stringify(facts, null, 2));
const lines = [`## Long-recording soak test (macOS): ${passed ? "passed" : "FAILED"}`, "",
  `${facts.app ?? "The app"} on macOS ${facts.macos ?? ""}. Recorded for ${facts.recordedSeconds ?? "?"} s (${minutes} min asked), sampled every minute; warm-up ${warmup} min.`, ""];
for (const f of failures) lines.push(`- FAIL: ${f}`);
if (facts.growth) {
  lines.push("", "| After the warm-up | Change |", "|---|---|");
  for (const [k, v] of Object.entries(facts.growth)) lines.push(`| ${k} | ${v} |`);
}
lines.push("");
if (calls > 1) lines.push(`- Calls in this run of the app: ${facts.calls} of ${calls}`);
for (const [k, v] of Object.entries(facts.growthOverCalls ?? {})) lines.push(`- ${k} over the short calls: ${v}`);
for (const k of ["appCpuPct", "webviewCpuPct", "uploadedAfterSeconds", "upload", "declaredSeconds", "oggSeconds", "oggPages", "requests", "appErrorLines"]) {
  if (facts[k] !== undefined) lines.push(`- ${k}: ${facts[k]}`);
}
if (facts.notAnswered?.length) lines.push(`- Not answered by the stand-in (404): ${facts.notAnswered.join(", ")}`);
for (const n of notes) lines.push(`- Note: ${n}`);
lines.push("", `Bounds: ${facts.bounds}.`);
const md = `${lines.join("\n")}\n`;
writeFileSync(join(out, "summary.md"), md);
if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, md);
console.log(md);
process.exit(passed ? 0 : 1);
