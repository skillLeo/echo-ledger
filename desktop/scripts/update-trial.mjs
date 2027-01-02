// The update trial, for desktop-update-trial.yml: the version people have is installed on a clean GitHub runner and used
// (signed in, two recordings), the new version is installed over it as a person does, and what must survive is checked:
// the sign-in, the settings and the recordings that were not uploaded yet. Then the new version records, and at last the
// old version is put back over it (the way back).
//
//   1. The old app, signed in to the stand-in server on 127.0.0.1 (soak-stand-in.mjs) as an invented person's device.
//   2. Recording A, a minute, starts. The server goes away (--away: no internet), A is stopped and finished: it waits
//      in the upload queue.
//   3. Recording B starts, and the update comes in the middle of it. Windows: the setup runs over the running app
//      (silently, /S), which ends the app. Mac: the app is ended at once, as by a power cut, then replaced.
//   4. The new app starts, still without internet: it must run, and A and B must still be on the disk.
//   5. The server is back: A is uploaded once, whole, the same bytes the old version kept. B is offered as a recovered
//      recording or uploaded once. The settings the old version kept are the same.
//   6. Recording C, --minutes long, with the new version: uploaded, whole, the right length.
//   7. The old version over the new one: it starts, is signed in, and says nothing of a broken file.
//
// The stored sign-in is looked at point by point, each with its own line in the result: the new version is still signed in;
// a Mac's keychain did not ask for the password, neither the new version nor the old one put back, when both have the same
// signature; and the old version put back reads the sign-in that the new one left. Each that is not so fails the trial.
//
// The sound card is virtual (VB-Cable or BlackHole) and plays soak-audio.mjs's made-up voices. A Mac: the first start of
// a build with another signature asks once for the password of the keychain the sign-in is kept in (net/secrets.rs). When
// that happens, the trial says so and gives the person's "Always Allow" with the `security` tool, to see what comes after it.
// Only on a GitHub runner: it changes the app's sign-in, settings and data, permissions and sound devices. Never any
// audio in --out.
//   node desktop/scripts/update-trial.mjs --old <setup.exe|.dmg> --new <setup.exe|.dmg> [--minutes 2] [--out dir]
// Plain Node, no packages.
import { execFileSync, spawn, spawnSync } from "node:child_process";
import { createHash, randomBytes, randomUUID } from "node:crypto";
import { appendFileSync, closeSync, existsSync, mkdirSync, openSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync } from "node:fs";
import { homedir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const options = { minutes: "2" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
const windows = process.platform === "win32";
if (process.env.GITHUB_ACTIONS !== "true" || !process.env.RUNNER_TEMP || !(windows || process.platform === "darwin")) {
  console.error("update-trial.mjs runs on a GitHub Windows or macOS runner only: it replaces the app, its sign-in, settings and data.");
  process.exit(2);
}

const temp = process.env.RUNNER_TEMP;
const out = resolve(options.out ?? join(temp, "trial"));
const work = join(temp, "trial-work"); // sound, uploads, the keychain: never kept
for (const dir of [out, work]) mkdirSync(dir, { recursive: true });
const identifier = "com.echoledger.desktop";
const dataDir = windows ? join(process.env.APPDATA, identifier) : join(homedir(), "Library", "Application Support", identifier);
const recordingsDir = join(dataDir, "recordings");
const settingsFile = join(dataDir, "settings.json");
const requestsLog = join(out, "requests.jsonl");
const uploadsLog = join(out, "uploads.jsonl");
const awayFile = join(work, "server-is-away");
const keychain = join(work, "trial.keychain-db");
const keychainPassword = randomBytes(16).toString("hex");
const minutes = Number(options.minutes);

const facts = { system: windows ? "Windows" : "macOS", passed: [], failures: [], notes: [] };
const say = (text) => console.log(`[${new Date().toISOString().slice(11, 19)}] ${text}`);
const pass = (text) => { facts.passed.push(text); say(`ok: ${text}`); };
const fail = (text) => { facts.failures.push(text); console.log(`::error title=Update trial::${text}`); };
const note = (text) => { facts.notes.push(text); console.log(`::warning title=Update trial::${text}`); };
const check = (good, yes, no) => (good ? pass(yes) : fail(no));
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const run = (file, args, opts = {}) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"], ...opts });
const tryRun = (file, args, opts) => { try { return run(file, args, opts); } catch { return ""; } };
const pwsh = (script) => run("pwsh", ["-NoProfile", "-NonInteractive", "-Command", script]);
const lines = (file) => (existsSync(file) ? readFileSync(file, "utf8").split("\n").filter(Boolean).flatMap((l) => { try { return [JSON.parse(l)]; } catch { return []; } }) : []);
const requests = () => lines(requestsLog).filter((r) => r.method);
const uploads = () => lines(uploadsLog).filter((u) => u.role === "primary");
const size = (path) => { try { return statSync(path).size; } catch { return -1; } };
const sha256 = (path) => createHash("sha256").update(readFileSync(path)).digest("hex");
const folders = () => (existsSync(recordingsDir) ? readdirSync(recordingsDir, { withFileTypes: true }).filter((d) => d.isDirectory()).map((d) => d.name) : []);
/** Waits until `ready` gives something, at most `seconds`; what it gave, or null. */
async function until(seconds, ready) {
  for (let waited = 0; waited < seconds * 1000; waited += 500) {
    const got = ready();
    if (got) return got;
    await sleep(500);
  }
  return null;
}

// ---- The app: installed, started, ended ------------------------------------------------------------------------------
const macApp = "/Applications/EchoLedger.app";
let exe = null;
let appPid = null;
let starts = 0;
const alive = () => {
  if (appPid === null) return false;
  try { process.kill(appPid, 0); return true; } catch { return false; }
};

/** The package installed as a person installs it. Windows: the setup, silently. Mac: the .dmg's app replaces the old. */
async function install(pkg) {
  if (windows) {
    const done = spawnSync(pkg, ["/S"], { timeout: 300000 });
    if (done.status !== 0) throw new Error(`The setup ended with ${done.status ?? done.signal}.`);
    const dir = pwsh("$e = Get-ItemProperty 'HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\Uninstall\\EchoLedger' -ErrorAction SilentlyContinue; if ($e.InstallLocation) { $e.InstallLocation.Trim('\"') } else { Join-Path $env:LOCALAPPDATA 'EchoLedger' }").trim();
    const name = readdirSync(dir).find((f) => f.endsWith(".exe") && f !== "uninstall.exe");
    if (!name) throw new Error(`No app in ${dir} after the setup.`);
    exe = join(dir, name);
    return pwsh(`((Get-Item '${exe}').VersionInfo.ProductVersion -split '[ +]')[0]`).trim();
  }
  const mount = join(work, `mount-${randomBytes(3).toString("hex")}`);
  mkdirSync(mount);
  run("hdiutil", ["attach", "-nobrowse", "-readonly", "-mountpoint", mount, pkg]);
  try {
    rmSync(macApp, { recursive: true, force: true });
    run("ditto", [join(mount, "EchoLedger.app"), macApp]);
  } finally {
    tryRun("hdiutil", ["detach", "-force", mount]);
  }
  const plist = join(macApp, "Contents", "Info.plist");
  exe = join(macApp, "Contents", "MacOS", run("/usr/libexec/PlistBuddy", ["-c", "Print :CFBundleExecutable", plist]).trim());
  return run("/usr/libexec/PlistBuddy", ["-c", "Print :CFBundleShortVersionString", plist]).trim();
}
const requirement = () => run("codesign", ["-d", "-r-", macApp]).match(/designated => (.*)/)?.[1] ?? "";

/** Starts the app as a person does; its own words go to app-<n>.txt. */
async function start() {
  starts += 1;
  const said = join(out, `app-${starts}.txt`);
  if (windows) {
    const fd = openSync(said, "a");
    const child = spawn(exe, [], { stdio: ["ignore", fd, fd], detached: true });
    child.unref();
    closeSync(fd);
    appPid = child.pid;
  } else {
    writeFileSync(said, "");
    run("open", ["-n", "--stdout", said, "--stderr", said, macApp]);
    const pid = await until(30, () => tryRun("pgrep", ["-f", `${macApp}/Contents/MacOS/`]).split("\n").filter(Boolean)[0]);
    if (!pid) throw new Error("The app did not start within 30 s.");
    appPid = Number(pid);
  }
  return said;
}
/** The app is gone at once, as when the power goes. */
async function kill() {
  if (windows) tryRun("taskkill", ["/F", "/T", "/PID", String(appPid)]);
  else tryRun("kill", ["-9", String(appPid)]);
  await until(20, () => !alive());
}
/** Quit, as from the menu (a Mac). Windows keeps the app in the notification area, so there it is ended. */
async function quit() {
  if (windows) return kill();
  tryRun("osascript", ["-e", `tell application id "${identifier}" to quit`], { timeout: 20000 });
  if (!(await until(30, () => !alive()))) { note("Quit did not end the app within 30 s: it was ended."); await kill(); }
}
/** A Mac: the person's "Always Allow" for the app that stands there now, and its next start. */
async function allowAlways(picture) {
  tryRun("screencapture", ["-x", join(out, picture)]);
  await kill();
  const cdhash = spawnSync("codesign", ["-dvvv", macApp], { encoding: "utf8" }).stderr.match(/^CDHash=(\w+)/m)?.[1];
  for (const account of ["app-secrets", "device-token"]) {
    tryRun("security", ["set-generic-password-partition-list", "-s", identifier, "-a", account, "-S", `apple-tool:,apple:,cdhash:${cdhash}`, "-k", keychainPassword, keychain]);
  }
  await start();
}
/** Start or stop recording: Ctrl+Alt+Shift+R, on a Mac Control+Option+Command+R. */
function shortcut() {
  if (!windows) return tryRun("osascript", ["-e", 'tell application "System Events" to key code 15 using {control down, option down, command down}']);
  return pwsh(`Add-Type -Namespace El -Name Keys -MemberDefinition '[DllImport("user32.dll")] public static extern void keybd_event(byte vk, byte scan, uint flags, UIntPtr extra);'
    foreach ($k in 0x11,0x12,0x10,0x52) { [El.Keys]::keybd_event($k,0,0,[UIntPtr]::Zero); Start-Sleep -Milliseconds 40 }
    foreach ($k in 0x52,0x10,0x12,0x11) { [El.Keys]::keybd_event($k,0,2,[UIntPtr]::Zero); Start-Sleep -Milliseconds 40 }`);
}
/** A recording started with the shortcut: its folder, once its sound file grows. */
async function record(name) {
  const before = new Set(folders());
  for (const attempt of [1, 2, 3]) {
    shortcut();
    const fresh = await until(20, () => folders().find((f) => !before.has(f) && size(join(recordingsDir, f, "mic.wav")) > 44));
    if (fresh) { say(`Recording ${name} runs in ${fresh}.`); return { name, folder: join(recordingsDir, fresh), startedAt: Date.now() }; }
    note(`Recording ${name}: the shortcut (try ${attempt}) started nothing within 20 s.`);
  }
  throw new Error(`Recording ${name} did not start.`);
}
/** The signed-in app of this version has asked the server for its config after `since`. */
const greeted = (version, since) => requests().find((r) => r.path === "/api/config" && r.status === 200 && r.at >= since && (r.app === null || r.app === version));
const upload = (recording) => uploads().filter((u) => u.sha256 === recording.sha);

/** What the settings file holds, without what changes by itself. */
const settings = () => JSON.parse(readFileSync(settingsFile, "utf8"));

let server = null;
let player = null;
let keychainsBefore = [];
let defaultBefore = "";
try {
  // ---- Sound and permissions ------------------------------------------------------------------------------------------
  if (windows) {
    pwsh(`foreach ($k in 'HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\CapabilityAccessManager\\ConsentStore\\microphone','HKCU:\\Software\\Microsoft\\Windows\\CurrentVersion\\CapabilityAccessManager\\ConsentStore\\microphone\\NonPackaged','HKLM:\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\CapabilityAccessManager\\ConsentStore\\microphone') { if (-not (Test-Path $k)) { $null = New-Item -Path $k -Force }; Set-ItemProperty -Path $k -Name Value -Value Allow }
      # No such window is the usual case, and PowerShell would end with 1 because of it.
      Get-Process -Name WWAHost -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
      exit 0`);
  } else {
    for (const kind of ["output", "system", "input"]) run("SwitchAudioSource", ["-t", kind, "-s", "BlackHole 2ch"]);
  }
  const call = join(work, "call.wav");
  run(process.execPath, [join(here, "soak-audio.mjs"), call]);
  player = windows
    ? spawn("powershell.exe", ["-NoProfile", "-Command", `$p = New-Object System.Media.SoundPlayer '${call}'; $p.PlayLooping(); Start-Sleep -Seconds 7200`], { stdio: "ignore", windowsHide: true })
    : spawn("sh", ["-c", 'while :; do afplay "$1" || exit 1; done', "sh", call], { stdio: "ignore", detached: true });

  // ---- The stand-in server and the invented person's sign-in ----------------------------------------------------------
  const token = randomBytes(24).toString("hex");
  console.log(`::add-mask::${token}`);
  const ready = join(work, "ready.json");
  server = spawn(process.execPath, [join(here, "soak-stand-in.mjs"), "--log", requestsLog, "--ready", ready, "--files", join(work, "uploads"),
    "--summary", uploadsLog, "--away", awayFile], { env: { ...process.env, SOAK_TOKEN: token }, stdio: "ignore" });
  if (!(await until(30, () => existsSync(ready)))) throw new Error("The stand-in server did not start within 30 s.");
  const serverUrl = `http://127.0.0.1:${JSON.parse(readFileSync(ready, "utf8")).port}`;

  // ---- 1. The old version ---------------------------------------------------------------------------------------------
  const old = await install(options.old);
  facts.old = old;
  let oldRequirement = "";
  if (windows) {
    run("cmdkey", [`/generic:device-token.${identifier}`, "/user:device-token", `/pass:${token}`]);
  } else {
    keychainsBefore = run("security", ["list-keychains", "-d", "user"]).split("\n").map((l) => l.trim().replace(/^"|"$/g, "")).filter(Boolean);
    defaultBefore = tryRun("security", ["default-keychain", "-d", "user"]).trim().replace(/^"|"$/g, "");
    run("security", ["create-keychain", "-p", keychainPassword, keychain]);
    run("security", ["set-keychain-settings", keychain]);
    run("security", ["unlock-keychain", "-p", keychainPassword, keychain]);
    run("security", ["list-keychains", "-d", "user", "-s", keychain, ...keychainsBefore]);
    run("security", ["default-keychain", "-d", "user", "-s", keychain]);
    // The old app moves this into an item of its own at its first start (net/secrets.rs), as on a person's Mac.
    run("security", ["add-generic-password", "-s", identifier, "-a", "device-token", "-w", token, "-A", keychain]);
    oldRequirement = requirement();
    // The person's yes to the microphone and the computer's sound, for the old version's signature: macOS keeps it for a
    // new version only when that has the same one.
    const blob = join(work, "requirement.bin");
    run("csreq", ["-r-", "-b", blob], { input: oldRequirement, stdio: ["pipe", "pipe", "pipe"] });
    const csreq = readFileSync(blob).toString("hex");
    for (const service of ["kTCCServiceMicrophone", "kTCCServiceAudioCapture"]) {
      const sql = `INSERT OR REPLACE INTO access (service, client, client_type, auth_value, auth_reason, auth_version, csreq, flags) VALUES ('${service}', '${identifier}', 0, 2, 2, 1, X'${csreq}', 0)`;
      run("sqlite3", [join(homedir(), "Library", "Application Support", "com.apple.TCC", "TCC.db"), sql]);
      run("sudo", ["-n", "sqlite3", "/Library/Application Support/com.apple.TCC/TCC.db", sql]);
    }
    tryRun("killall", ["tccd"]);
    tryRun("sudo", ["-n", "killall", "tccd"]);
  }
  mkdirSync(dataDir, { recursive: true });
  writeFileSync(settingsFile, JSON.stringify({
    serverUrl, pins: [], deviceId: "01soakwindowsrunner00000", deviceName: "Trial computer", signInId: randomUUID(),
    onboardingDone: true, consentAcknowledged: true, closeTipShown: true, trayTipShown: true, shareNotice: false,
    privateCallsMigrated: true, privateCallsNotice: false, afterCall: "always_transcribe", afterCallNotice: false,
    captionsOnRecord: false, skipCallsShorterThanS: 7, autoMode: false, askUnknownApps: false, autostart: false,
    appLock: false, screenMoments: false, sendDiagnostics: false, activityNotifications: false,
  }, null, 2));
  // The automatic Share Check ran for this app, so its test windows don't open 90 s after the start.
  writeFileSync(join(dataDir, "share-check.json"), JSON.stringify({ checks: [{ at: new Date().toISOString(), osBuild: "trial", appVersion: old, result: "pass", reason: null, methods: [], why: "first" }], guided: [] }));

  let since = new Date().toISOString();
  await start();
  if (!(await until(120, () => greeted(old, since)))) throw new Error(`${old} did not sign in to the stand-in within 120 s.`);
  pass(`${old} is installed and signed in`);
  await sleep(15000);

  // ---- 2. Recording A, finished without internet ------------------------------------------------------------------------
  const a = await record("A");
  await sleep(60000);
  writeFileSync(awayFile, "");
  shortcut();
  a.file = await until(120, () => ["recording.ogg", "recording.flac"].map((f) => join(a.folder, f)).find((f) => size(f) > 0));
  if (!a.file) throw new Error("Recording A was not finished within 120 s.");
  await sleep(15000);
  a.sha = sha256(a.file);
  a.size = size(a.file);
  check(uploads().length === 0, `recording A (${a.size} bytes) waits on the computer, the server is away`, "Recording A was uploaded although the server was away.");

  // ---- 3. Recording B, and the update in the middle of it ----------------------------------------------------------------
  const b = await record("B");
  await sleep(45000);
  const kept = settings();
  if (!windows) await kill();
  const next = await install(options.new);
  facts.new = next;
  if (windows) check(await until(20, () => !alive()), "the setup over the running app ended it", "The old app still runs after the setup.");
  b.wav = size(join(b.folder, "mic.wav"));
  check(existsSync(a.file) && sha256(a.file) === a.sha, `${next} is installed over ${old}; recording A is untouched`, "Recording A changed or is gone after the installation.");
  check(b.wav > 32000 * 30, `recording B was cut off by the update; ${Math.round((b.wav - 44) / 32000)} s of it are on the disk`, `Recording B has only ${b.wav} bytes of sound after the installation.`);
  if (!windows) {
    // Only builds of main, v1.1 and a v* tag carry our identity. macOS takes any other one for a foreign app and keeps the
    // sign-in from it: such a file is never released, and nothing after this would say anything about the update.
    if (/^Signature=adhoc/m.test(spawnSync("codesign", ["-dv", macApp], { encoding: "utf8" }).stderr)) {
      throw new Error("This Mac file has no signature of ours: it was not built on v1.1 or a tag. Not a file to release, and not one to try the update with.");
    }
    const same = requirement() === oldRequirement;
    facts.sameSignature = same;
    (same ? pass : note)(same ? "the new Mac app has the old one's signature, so macOS keeps its permissions" : `The new Mac app has another signature than ${old}: macOS takes it for another app.`);
  }

  // ---- 4. The new version's first start, still without internet ----------------------------------------------------------
  await start();
  await sleep(45000);
  check(alive(), `${next} runs without internet`, `${next} stopped within 45 s of its first start without internet.`);
  check(existsSync(a.file) && sha256(a.file) === a.sha, "recording A is still there after the first start", "Recording A is gone after the new version's first start.");

  // ---- 5. Internet again -------------------------------------------------------------------------------------------------
  since = new Date().toISOString();
  rmSync(awayFile, { force: true });
  let hello = await until(150, () => greeted(next, since));
  if (!hello && !windows) {
    facts.askedForPassword = true;
    note(`${next} did not sign in by itself within 150 s of its first start with internet. Now "Always Allow" is given, to see whether it only waited for the keychain's question.`);
    since = new Date().toISOString();
    await allowAlways("first-start.png");
    hello = await until(150, () => greeted(next, since));
  }
  check(hello, `${next} is still signed in, nobody had to sign in again`, `${next} is not signed in after the update.`);
  if (!windows && facts.sameSignature) {
    check(!facts.askedForPassword, `macOS did not ask for the keychain password: ${next} read the sign-in of ${old} by itself`,
      `${next} did not read the sign-in of ${old} by itself, although both have the same signature: ${hello ? "macOS asked for the keychain password" : "also not after the person's Always Allow"}.`);
  }
  const now = settings();
  const lost = Object.keys(kept).filter((k) => JSON.stringify(kept[k]) !== JSON.stringify(now[k]));
  check(lost.length === 0, `all ${Object.keys(kept).length} settings are as before`, `Settings changed by the update: ${lost.map((k) => `${k} ${JSON.stringify(kept[k])} -> ${JSON.stringify(now[k])}`).join("; ")}`);
  await until(240, () => upload(a).length);
  await sleep(60000); // long enough for a second copy to show
  check(upload(a).length === 1 && upload(a)[0].ok, "recording A was uploaded once, whole, the same bytes as before the update", `Recording A was uploaded ${upload(a).length} times.`);
  const others = uploads().filter((u) => u.sha256 !== a.sha);
  const isBack = () => uploads().some((u) => u.sha256 !== a.sha) || ["recording.ogg", "recording.flac"].some((f) => size(join(b.folder, f)) > 0);
  const recovered = isBack();
  check(others.length === 1 || (others.length === 0 && recovered),
    others.length ? `recording B was recovered and uploaded once (${Math.round(Number(others[0].declared_duration_ms) / 1000)} s)` : "recording B was recovered and waits for Keep or Discard",
    `Recording B was not recovered (uploads: ${others.length}, in its folder: ${existsSync(b.folder) ? readdirSync(b.folder).join(", ") : "no folder"}).`);

  if (!recovered) {
    // Failed already. What it means for the person: is it gone for good, or does the next start bring it back?
    await kill();
    await start();
    note(await until(120, isBack) ? "Recording B came back only when the app was started again." : "Recording B did not come back at the next start either.");
    await sleep(20000);
  }

  // ---- 6. Recording C, with the new version --------------------------------------------------------------------------------
  const before = uploads().length;
  const c = await record("C");
  await sleep(minutes * 60000);
  shortcut();
  const seconds = (Date.now() - c.startedAt) / 1000;
  const sent = await until(300, () => uploads()[before]);
  if (!sent) fail(`Recording C (${next}) did not reach the server within 5 minutes.`);
  else {
    const declared = Number(sent.declared_duration_ms) / 1000;
    check(sent.ok && Math.abs(declared - seconds) < 10, `${next} recorded ${Math.round(seconds)} s and the server has it whole (${declared} s, ${sent.channels} channels)`, `Recording C: ${declared} s declared for ${Math.round(seconds)} s, whole: ${sent.ok}.`);
    const ogg = JSON.parse(spawnSync(process.execPath, [join(here, "ogg-check.mjs"), sent.file], { encoding: "utf8" }).stdout || "{}");
    check(ogg.problems?.length === 0, "the file of recording C has no fault", `The file of recording C: ${ogg.problems?.join("; ") ?? "not readable"}`);
  }
  await sleep(5000);
  await quit();
  check(!alive(), `${next} quits`, `${next} does not quit.`);

  // ---- 7. The way back -------------------------------------------------------------------------------------------------------
  const back = await install(options.old);
  since = new Date().toISOString();
  await start();
  let again = await until(90, () => greeted(back, since));
  const byItself = Boolean(again);
  if (!again && !windows) {
    note(`${back}, put back, did not sign in by itself within 90 s. Now "Always Allow" is given, to see whether it only waited for the keychain's question.`);
    since = new Date().toISOString();
    await allowAlways("way-back.png");
    again = await until(150, () => greeted(back, since));
  }
  check(again, `${back} put back over ${next} starts and is signed in`, `${back} put back over ${next} is not signed in: it does not read the sign-in that ${next} left.`);
  if (!windows && facts.sameSignature && again) {
    check(byItself, `macOS did not ask ${back} for the keychain password when it was put back`, `macOS asked for the keychain password when ${back} was put back, although it has the signature of ${next}.`);
  }
  check(alive(), `${back} runs after the way back`, `${back} stopped after the way back.`);
} catch (error) {
  fail(error?.message ?? String(error));
  console.log(error?.stack ?? "");
} finally {
  if (alive()) await kill();
  if (player && player.exitCode === null) { try { if (windows) player.kill(); else process.kill(-player.pid); } catch { /* gone */ } }
  if (server && server.exitCode === null) server.kill();
  if (keychainsBefore.length) tryRun("security", ["list-keychains", "-d", "user", "-s", ...keychainsBefore]);
  if (defaultBefore) tryRun("security", ["default-keychain", "-d", "user", "-s", defaultBefore]);
  if (!windows) tryRun("security", ["delete-keychain", keychain]);
}

for (const file of readdirSync(out).filter((f) => /^app-\d+\.txt$/.test(f))) {
  for (const line of readFileSync(join(out, file), "utf8").split("\n").filter((l) => /panicked/.test(l)).slice(0, 3)) fail(`The app panicked (${file}): ${line}`);
}
const good = facts.failures.length === 0;
const md = [`## Update trial, ${facts.system} ${process.arch}: ${good ? "passed" : "FAILED"}`, "", `${facts.old ?? "?"} to ${facts.new ?? "?"}`, "",
  ...facts.passed.map((p) => `- ok: ${p}`), ...facts.failures.map((f) => `- FAILED: ${f}`), ...facts.notes.map((n) => `- Note: ${n}`), ""].join("\n");
writeFileSync(join(out, "summary.md"), md);
writeFileSync(join(out, "summary.json"), JSON.stringify(facts, null, 2));
if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, md);
console.log(md);
process.exit(good ? 0 : 1);
