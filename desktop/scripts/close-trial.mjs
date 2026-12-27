// The close trial, for desktop-close-trial.yml: the installed app is ended again and again the way a setup ends it
// (Windows' Restart Manager, RmShutdown with force, as Tauri's installer calls it), above all when it is busy, and it must
// never end in a crash nor lose a second of a recording. Four states, in turn:
//
//   just ended      the server is there; a recording is stopped, and up to 1.2 s later the app is ended
//   upload waits    no server; a finished recording waits in the queue, another one runs, and the app is ended
//   no internet     no server; a recording runs, and the app is ended
//   called off      a log-out asks while a recording runs, and is called off: that recording is kept, a new one starts by
//                   itself and says so, and then the app is ended as before
//
// Every tenth time the setup itself is run over the running app. After the last time the server is back, the app starts
// once more, and every recording must be there once, whole and as long as it ran.
//
// Only on a GitHub Windows runner: it changes the app's sign-in, settings and data. Never any audio in --out.
//   node desktop/scripts/close-trial.mjs --setup <setup.exe> [--rounds 40] [--first 0] [--sound true|false] [--out dir]
// Plain Node, no packages.
import { spawn, spawnSync, execFileSync } from "node:child_process";
import { randomBytes, randomUUID } from "node:crypto";
import { appendFileSync, closeSync, existsSync, mkdirSync, openSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { createInterface } from "node:readline";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const options = { rounds: "40", first: "0", sound: "true" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
if (process.env.GITHUB_ACTIONS !== "true" || !process.env.RUNNER_TEMP || process.platform !== "win32") {
  console.error("close-trial.mjs runs on a GitHub Windows runner only: it replaces the app, its sign-in, settings and data.");
  process.exit(2);
}

const STATES = ["just ended", "upload waits", "no internet", "called off"];
const RECORD_MS = 8000;
/** What a recording may be shorter or longer than the time it ran: the key's way to the app and back. */
const SLACK_MS = 2500;
/** Restart Manager ends an app by force after 30 s; one that quits by itself is long gone by then. */
const GONE_WITHIN_S = 45;
/** Longer than this, and it did not end by itself: Restart Manager ends an app by force after 30 s, and it exits with 0 then too. */
const LONGEST_MS = 10_000;

const temp = process.env.RUNNER_TEMP;
const out = resolve(options.out ?? join(temp, "close-trial"));
const work = join(temp, "close-trial-work"); // sound and uploads: never kept
for (const dir of [out, work]) mkdirSync(dir, { recursive: true });
const identifier = "com.echoledger.desktop";
const dataDir = join(process.env.APPDATA, identifier);
const recordingsDir = join(dataDir, "recordings");
const awayFile = join(work, "server-is-away");
const uploadsLog = join(out, "uploads.jsonl");

const facts = { rounds: [], failures: [], sound: options.sound };
const say = (text) => console.log(`[${new Date().toISOString().slice(11, 19)}] ${text}`);
const fail = (text) => { facts.failures.push(text); console.log(`::error title=Close trial::${text}`); };
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const pwsh = (script) => execFileSync("pwsh", ["-NoProfile", "-NonInteractive", "-Command", script], { encoding: "utf8" });
const lines = (file) => (existsSync(file) ? readFileSync(file, "utf8").split("\n").filter(Boolean).flatMap((l) => { try { return [JSON.parse(l)]; } catch { return []; } }) : []);
const size = (path) => { try { return statSync(path).size; } catch { return -1; } };
const folders = () => (existsSync(recordingsDir) ? readdirSync(recordingsDir, { withFileTypes: true }).filter((d) => d.isDirectory()).map((d) => d.name) : []);
const finished = (folder) => ["recording.ogg", "recording.flac"].some((f) => size(join(recordingsDir, folder, f)) > 0);
/** Its files are finished, or it has arrived already: then its folder is gone. */
const kept = (r) => finished(r.folder) || lines(uploadsLog).some((u) => u.client_ref === r.id && u.role === "primary");
async function until(seconds, ready) {
  for (const end = Date.now() + seconds * 1000; Date.now() < end; await sleep(100)) {
    const got = ready();
    if (got) return got;
  }
  return null;
}

// ---- Keys and Restart Manager: one PowerShell that stays, so that nothing waits for it to start ------------------------
const HELPER = `
Add-Type -Namespace El -Name Keys -MemberDefinition '[DllImport("user32.dll")] public static extern void keybd_event(byte vk, byte scan, uint flags, UIntPtr extra);'
Add-Type -Namespace El -Name Rm -MemberDefinition '
[DllImport("rstrtmgr.dll", CharSet = CharSet.Unicode)] public static extern int RmStartSession(out uint session, int flags, System.Text.StringBuilder key);
[DllImport("rstrtmgr.dll", CharSet = CharSet.Unicode)] public static extern int RmRegisterResources(uint session, uint files, string[] names, uint apps, IntPtr processes, uint services, string[] serviceNames);
[DllImport("rstrtmgr.dll")] public static extern int RmShutdown(uint session, uint flags, IntPtr progress);
[DllImport("rstrtmgr.dll")] public static extern int RmEndSession(uint session);'
Add-Type -Namespace El -Name Session -MemberDefinition '
public delegate bool Each(IntPtr window, IntPtr data);
[DllImport("user32.dll")] public static extern bool EnumWindows(Each each, IntPtr data);
[DllImport("user32.dll")] public static extern uint GetWindowThreadProcessId(IntPtr window, out uint process);
[DllImport("user32.dll")] public static extern IntPtr SendMessageTimeoutW(IntPtr window, uint message, IntPtr wparam, IntPtr lparam, uint flags, uint ms, out IntPtr result);
public static int Tell(uint app, uint message) {
  var windows = new System.Collections.Generic.List<IntPtr>();
  EnumWindows((window, data) => { uint of; GetWindowThreadProcessId(window, out of); if (of == app) windows.Add(window); return true; }, IntPtr.Zero);
  IntPtr result;
  foreach (var window in windows) SendMessageTimeoutW(window, message, IntPtr.Zero, IntPtr.Zero, 0, 30000, out result);
  return windows.Count;
}'
[Console]::Out.WriteLine('ready')
while ($null -ne ($line = [Console]::In.ReadLine())) {
  if ($line -eq 'shortcut') {
    foreach ($k in 0x11,0x12,0x10,0x52) { [El.Keys]::keybd_event($k,0,0,[UIntPtr]::Zero); Start-Sleep -Milliseconds 40 }
    foreach ($k in 0x52,0x10,0x12,0x11) { [El.Keys]::keybd_event($k,0,2,[UIntPtr]::Zero); Start-Sleep -Milliseconds 40 }
    [Console]::Out.WriteLine('0')
  } elseif ($line -match '^called off (\\d+)$') {
    # What a log-out sends: the question to every window of the app (WM_QUERYENDSESSION), then that it does not come (WM_ENDSESSION, 0).
    $told = [El.Session]::Tell([uint32]$Matches[1], 0x11)
    $null = [El.Session]::Tell([uint32]$Matches[1], 0x16)
    [Console]::Out.WriteLine([string]$told)
  } else {
    $session = [uint32]0
    $key = [System.Text.StringBuilder]::new(64)
    $code = [El.Rm]::RmStartSession([ref]$session, 0, $key)
    if ($code -eq 0) {
      $code = [El.Rm]::RmRegisterResources($session, 1, [string[]]@($line), 0, [IntPtr]::Zero, 0, $null)
      if ($code -eq 0) { $code = [El.Rm]::RmShutdown($session, 1, [IntPtr]::Zero) }
      $null = [El.Rm]::RmEndSession($session)
    }
    [Console]::Out.WriteLine([string]$code)
  }
}`;
let helper = null;
const answers = [];
const waiting = [];
function startHelper() {
  const file = join(work, "helper.ps1");
  writeFileSync(file, HELPER);
  helper = spawn("pwsh", ["-NoProfile", "-NonInteractive", "-File", file], { stdio: ["pipe", "pipe", "inherit"], windowsHide: true });
  createInterface({ input: helper.stdout }).on("line", (line) => { const next = waiting.shift(); if (next) next(line); else answers.push(line); });
}
const answer = () => (answers.length ? Promise.resolve(answers.shift()) : new Promise((done) => waiting.push(done)));
const ask = (line) => { helper.stdin.write(`${line}\n`); return answer(); };

// ---- The app ---------------------------------------------------------------------------------------------------------
let exe = null;
let app = null;
let starts = 0;

function setup() {
  const done = spawnSync(options.setup, ["/S"], { timeout: 300000 });
  if (done.status !== 0) throw new Error(`The setup ended with ${done.status ?? done.signal}.`);
}

/** Starts the app; its own words go to app-<n>.txt. `code` is null while it runs. */
async function start() {
  starts += 1;
  const said = join(out, `app-${options.first}-${starts}.txt`);
  const fd = openSync(said, "a");
  const child = spawn(exe, [], { stdio: ["ignore", fd, fd] });
  closeSync(fd);
  app = { said, pid: child.pid, code: null, words: () => readFileSync(said, "utf8") };
  const mine = app;
  child.on("exit", (code, signal) => { mine.code = code ?? signal; });
  if (!(await until(90, () => app.code !== null || /main window ready/.test(app.words())))) throw new Error("The app's window was not ready within 90 s.");
  if (app.code !== null) throw new Error(`The app ended with ${app.code} while it started.`);
  await sleep(1000);
}

/** The recordings this start of the app says it began, by their number. */
const begun = () => [...app.words().matchAll(/recording started: .*recording ([0-9a-f-]{36})/g)].map((m) => m[1]);

async function record() {
  const before = new Set(folders());
  const known = begun().length;
  for (let attempt = 0; attempt < 3; attempt += 1) {
    await ask("shortcut");
    const id = await until(15, () => begun()[known]);
    if (!id) continue;
    const at = Date.now();
    const folder = await until(15, () => folders().find((f) => !before.has(f)));
    if (!folder) throw new Error(`Recording ${id} has no folder.`);
    return { id, folder, at, ran: null };
  }
  throw new Error("The shortcut started no recording.");
}

/** A log-out asks while a recording runs, and is called off: the recording it stopped, and the one that goes on. */
async function calledOff(number) {
  const stopped = await record();
  await sleep(RECORD_MS / 2);
  stopped.ran = Date.now() - stopped.at;
  const known = begun().length;
  const before = new Set(folders());
  const windows = await ask(`called off ${app.pid}`);
  if (!(Number(windows) > 0)) throw new Error(`The log-out reached ${windows} windows of the app.`);
  if (!kept(stopped)) fail(`${number} (called off): the recording was not kept before the log-out had its answer.`);
  const id = await until(15, () => begun()[known]);
  const at = Date.now();
  if (!id) throw new Error(`${number} (called off): no recording goes on after the log-out was called off.`);
  if (!new RegExp(`recording started: by log-out called off, .*recording ${id}`).test(app.words())) fail(`${number} (called off): something else began recording ${id}.`);
  const folder = await until(15, () => folders().find((f) => !before.has(f)));
  if (!folder) throw new Error(`Recording ${id} has no folder.`);
  return [stopped, { id, folder, at, ran: null }];
}

// ---- One time ----------------------------------------------------------------------------------------------------------
const recordings = [];
async function round(number) {
  const state = STATES[number % STATES.length];
  const bySetup = number % 10 === 9;
  if (state === "just ended" || state === "called off") rmSync(awayFile, { force: true });
  else writeFileSync(awayFile, "");
  await start();
  const mine = [];
  if (state === "upload waits") {
    const waits = await record();
    await sleep(RECORD_MS);
    waits.ran = Date.now() - waits.at;
    await ask("shortcut");
    if (!(await until(60, () => finished(waits.folder)))) fail(`${number} (${state}): the first recording was not finished within 60 s.`);
    mine.push(waits);
  }
  if (state === "called off") mine.push(...(await calledOff(number)));
  else mine.push(await record());
  const runs = mine.at(-1);
  await sleep(RECORD_MS);
  runs.ran = Date.now() - runs.at;
  if (state === "just ended") {
    await ask("shortcut");
    await sleep((number * 97) % 1200);
  }
  const from = Date.now();
  const code = bySetup ? (setup(), "0") : await ask(exe);
  await until(GONE_WITHIN_S, () => app.code !== null);
  const row = {
    number, state, by: bySetup ? "setup" : "Restart Manager", answered: code, exit: app.code, ms: Date.now() - from,
    kept: kept(runs), hung: /the quit hangs/.test(app.words()), panicked: /panicked/.test(app.words()), recordings: mine.map((r) => r.id),
  };
  facts.rounds.push(row);
  recordings.push(...mine.map((r) => ({ ...r, number, state })));
  say(`${number} ${state}, by ${row.by}: exit ${row.exit} after ${row.ms} ms, the recording ${row.kept ? "kept before the end" : "left for the next start"}${row.panicked ? ", PANICKED" : ""}`);
  if (app.code === null) throw new Error(`${number} (${state}): the app still runs ${GONE_WITHIN_S} s after it was ended.`);
  if (row.panicked) fail(`${number} (${state}): the app panicked: ${app.words().split("\n").find((l) => /panicked/.test(l))}`);
  if (app.code !== 0) fail(`${number} (${state}): the app ended with ${app.code}, not by itself.`);
  if (code !== "0") fail(`${number} (${state}): Restart Manager answered ${code}.`);
  if (row.ms > LONGEST_MS) fail(`${number} (${state}): the end took ${row.ms} ms, so the app was ended by force.`);
  if (row.hung) fail(`${number} (${state}): the quit hung, and the app ended without it.`);
  // One that was just stopped too: an end in the middle of finishing its files can leave some that no start can read.
  if (!row.kept) fail(`${number} (${state}): the recording was not kept before the app ended.`);
}

// ---- All of them -------------------------------------------------------------------------------------------------------
let server = null;
let player = null;
try {
  pwsh(`foreach ($k in 'HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\CapabilityAccessManager\\ConsentStore\\microphone','HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\CapabilityAccessManager\\ConsentStore\\microphone\\NonPackaged','HKLM:\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\CapabilityAccessManager\\ConsentStore\\microphone') { if (-not (Test-Path $k)) { $null = New-Item -Path $k -Force }; Set-ItemProperty -Path $k -Name Value -Value Allow }
    # No such window is the usual case, and PowerShell would end with 1 because of it.
    Get-Process -Name WWAHost -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    exit 0`);
  if (options.sound === "true") {
    const call = join(work, "call.wav");
    execFileSync(process.execPath, [join(here, "soak-audio.mjs"), call]);
    player = spawn("powershell.exe", ["-NoProfile", "-Command", `$p = New-Object System.Media.SoundPlayer '${call}'; $p.PlayLooping(); Start-Sleep -Seconds 7200`], { stdio: "ignore", windowsHide: true });
  }
  const token = randomBytes(24).toString("hex");
  console.log(`::add-mask::${token}`);
  const ready = join(work, "ready.json");
  server = spawn(process.execPath, [join(here, "soak-stand-in.mjs"), "--log", join(work, "requests.jsonl"), "--ready", ready, "--files", join(work, "uploads"),
    "--summary", uploadsLog, "--away", awayFile], { env: { ...process.env, SOAK_TOKEN: token }, stdio: "ignore" });
  if (!(await until(30, () => existsSync(ready)))) throw new Error("The stand-in server did not start within 30 s.");
  setup();
  const dir = pwsh("(Get-ItemProperty 'HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall\\EchoLedger').InstallLocation.Trim('\"')").trim();
  exe = join(dir, readdirSync(dir).find((f) => f.endsWith(".exe") && f !== "uninstall.exe"));
  facts.version = pwsh(`((Get-Item '${exe}').VersionInfo.ProductVersion -split '[ +]')[0]`).trim();
  execFileSync("cmdkey", [`/generic:device-token.${identifier}`, "/user:device-token", `/pass:${token}`]);
  mkdirSync(dataDir, { recursive: true });
  writeFileSync(join(dataDir, "settings.json"), JSON.stringify({
    serverUrl: `http://127.0.0.1:${JSON.parse(readFileSync(ready, "utf8")).port}`, pins: [], deviceId: "01soakwindowsrunner00000", deviceName: "Trial computer",
    signInId: randomUUID(), onboardingDone: true, consentAcknowledged: true, closeTipShown: true, trayTipShown: true, shareNotice: false,
    privateCallsMigrated: true, privateCallsNotice: false, afterCall: "always_transcribe", afterCallNotice: false, captionsOnRecord: false,
    autoMode: false, askUnknownApps: false, autostart: false, appLock: false, screenMoments: false, sendDiagnostics: false, activityNotifications: false,
  }));
  writeFileSync(join(dataDir, "share-check.json"), JSON.stringify({ checks: [{ at: new Date().toISOString(), osBuild: "trial", appVersion: facts.version, result: "pass", reason: null, methods: [], why: "first" }], guided: [] }));
  startHelper();
  if ((await answer()) !== "ready") throw new Error("The helper did not start.");

  const first = Number(options.first);
  for (let number = first; number < first + Number(options.rounds); number += 1) await round(number);

  // The server is back: every recording comes once, whole.
  rmSync(awayFile, { force: true });
  await start();
  const uploads = () => lines(uploadsLog).filter((u) => u.role === "primary");
  const arrived = await until(240, () => recordings.every((r) => uploads().some((u) => u.client_ref === r.id)));
  if (arrived) await sleep(15000); // long enough for a second copy to show
  if (/panicked/.test(app.words())) fail("The app panicked after the last start.");
  for (const r of recordings) {
    const got = uploads().filter((u) => u.client_ref === r.id);
    if (got.length !== 1 || !got[0].ok) {
      fail(`${r.number} (${r.state}): recording ${r.id} was uploaded ${got.length} times${got.length ? `, whole: ${got.map((u) => u.ok)}` : ""}.`);
      continue;
    }
    // The sound itself, page by page, and its own length: not what the app says of it.
    const file = JSON.parse(spawnSync(process.execPath, [join(here, "ogg-check.mjs"), got[0].file], { encoding: "utf8" }).stdout || "{}");
    if (file.problems?.length !== 0) fail(`${r.number} (${r.state}): the file of recording ${r.id}: ${file.problems?.join("; ") ?? "not readable"}.`);
    else if (!(Math.abs(file.durationMs - r.ran) <= SLACK_MS)) fail(`${r.number} (${r.state}): recording ${r.id} ran for ${r.ran} ms and is ${file.durationMs} ms long.`);
  }
} catch (error) {
  fail(String(error?.message ?? error));
} finally {
  helper?.stdin.end();
  player?.kill();
  server?.kill();
  if (app?.code === null) spawnSync("taskkill", ["/F", "/T", "/IM", exe.split("\\").at(-1)]);
}

const count = (test) => facts.rounds.filter(test).length;
const slowest = Math.max(0, ...facts.rounds.map((r) => r.ms));
const summary = [
  `## Close trial, ${facts.version ?? "?"} on ${process.arch}, from ${options.first}: ${facts.failures.length ? "FAILED" : "passed"}`, "",
  `Ended ${facts.rounds.length} times of ${options.rounds}: ${count((r) => r.panicked)} panics, ${count((r) => r.exit === 0 && r.ms <= LONGEST_MS && !r.hung)} by itself, ${count((r) => r.kept)} with the recording kept before the end, the slowest after ${slowest} ms. ${recordings.length} recordings. Sound card: ${options.sound}.`, "",
  ...STATES.map((s) => `- ${s}: ${count((r) => r.state === s)} times, ${count((r) => r.state === s && r.panicked)} panics`),
  ...facts.failures.map((f) => `- FAILED: ${f}`), "",
].join("\n");
writeFileSync(join(out, `rounds-${options.first}.json`), JSON.stringify(facts, null, 1));
if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, summary);
console.log(summary);
process.exit(facts.failures.length ? 1 : 0);
