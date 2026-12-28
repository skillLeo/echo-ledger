// The window tests (plan 40-QUALITY.md, section 5) in the REAL call window: the built app "EchoLedger Test" on a machine of
// GitHub's, its own test of the call window running (smoke.mjs), and this script doing to the computer what a person or bad
// luck would. MQ-06a's tests (../madad-window-tests) look at the page in a browser; these look at the app.
//
//   node run.mjs --app <EchoLedger Test.app | echoledger-test.exe> --out <folder> [--only plain,typing,clock,killed,changes,screen,narrow,busy,shared] [--minutes 180]
//
// - plain   nothing is done to it: tests 1, 2, 11 (the flag) and 13 (the keyboard) as the app itself measures them
// - typing  test 13: somebody types into another program during all of it, and every number has to arrive
// - alone   beside typing, and only when it is asked for: the same somebody types for a minute while no app of ours runs. What gets
//           lost or comes to the front there is the machine's own doing
// - back    tests 2, 12 and 14 looked at for longer, and only when it is asked for: the page's process is ended while every processor
//           is busy, and while the clock jumps, and it is watched for a minute whether and when the window is back
// - stuck   the busy half of "back", five rounds of it, and only when it is asked for: whether the app itself stands still for ever
//           (27 December 2026: 3 of 14 times). Its recording's files are measured every five seconds, and Windows is asked where it stands
// - again   only when it is asked for: the window's page is ended until the window is given up, and while every processor is busy
//           "Open again" is pressed. Five rounds. The app never stands still, the window or its small bar is there within a minute, the
//           recording is whole, and on Windows no window was built for it and none seen without its page
// - browser only when it is asked for, on Windows: the browser process under every window of the app is ended while every processor
//           is busy, five rounds, in every second one while the window is closed and the small bar stands alone. The same has to hold
// - clock   test 14: the computer's clock is put an hour on and back during the recording
// - killed  test 2: the process that draws the page is ended, and every line has to come back
// - changes tests 8, 7 and 2: another person in the middle of the call, a second call during it, and its process ended: the app
//           does them itself (smoke/changes.rs), nothing of the first person and nothing of the other call may stand in it
// - screen  test 4: the screen gets smaller while the window stands in its far corner
// - narrow  test 9: a screen 1024 wide and letters at 200%, once with the window's own words in English and once in Urdu, each with
//           a picture of the window and its made-up lines (English, Arabic, Urdu) to look at. The app has no Arabic words of its own
// - busy    test 12: every processor is kept busy
// - shared  test 11: the whole screen is shared, and nobody sees a window that says it is left out
// - many    test 2 again, with as many lines in the window as two and three hours of talk have
// - long    test 10, never by itself: the window stands for --minutes with a line every two seconds; every freeze of its page and
//           the memory of the app and of its page, once a minute. Ten minutes before the end the page's process is ended
// - unwatched  the same, and nobody looks into the page: what the test itself costs a page is not in it. Two pictures of the
//           window every ten minutes say whether it still draws; only the last ones are kept
//
// Made-up sound only, no account and no call. It types, changes the clock and the screen's size, and counts the screen's colours
// in memory (screen-mac.swift, screen-windows.ps1), so it runs on a machine of GitHub's and nowhere else. Only the call window's own place is ever kept as a picture (narrow), and the small bar's (again, browser). Plain Node, no packages.
import { execFile, execFileSync, spawn, spawnSync } from "node:child_process";
import { appendFileSync, existsSync, mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from "node:fs";
import { availableParallelism, release, tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { promisify } from "node:util";
import { answer, endAll, now, sleep, smoke, stands } from "./smoke.mjs";
import { alone, app as appHeld, back, busy, cameBack, clock, changes, DONE, grown, itself, killed, long, narrow, OPEN, shared, smaller, standing, stoodAfter, typing, unwatched, upTo, worse } from "./verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const mac = process.platform === "darwin";
if (process.env.GITHUB_ACTIONS !== "true" || process.env.RUNNER_ENVIRONMENT !== "github-hosted") {
  console.error("This types into whatever is in front, changes the clock and reads the screen: it runs on a machine of GitHub's only.");
  process.exit(2);
}

const options = { only: "plain,typing,clock,killed,changes,screen,narrow,busy,shared", minutes: "180" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
const out = resolve(options.out);
mkdirSync(out, { recursive: true });
const run = (file, args) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
const powershell = (...args) => run("powershell", ["-NoProfile", "-ExecutionPolicy", "Bypass", ...args]);
const program = mac
  ? join(resolve(options.app), "Contents", "MacOS", run("/usr/libexec/PlistBuddy", ["-c", "Print :CFBundleExecutable", join(resolve(options.app), "Contents", "Info.plist")]))
  : resolve(options.app);

/** Waits for a file that another process writes. */
async function file(path, ms) {
  for (const until = now() + ms; now() < until; await sleep(50)) if (existsSync(path)) return true;
  return false;
}

/** Another program with a text field, and somebody typing into it. */
async function typist(name = "typed") {
  const [typed, stop, ready] = [`${name}.json`, `${name}-stop`, `${name}-ready`].map((file) => join(out, file));
  if (!mac) {
    const child = spawn("powershell", ["-NoProfile", "-ExecutionPolicy", "Bypass", "-STA", "-File", join(here, "typist-windows.ps1"), "-Out", typed, "-Ready", ready, "-Stop", stop], { stdio: "inherit" });
    if (!(await file(ready, 60_000))) { child.kill(); return { why: "the program to type into did not start" }; }
    const front = readFileSync(ready, "utf8");
    return {
      why: front === "in front" ? null : `the program to type into was ${front}`,
      async end() {
        writeFileSync(stop, "");
        if (!(await file(typed, 20_000))) return { text: "", times: [] };
        await sleep(200);
        return JSON.parse(readFileSync(typed, "utf8"));
      }
    };
  }
  // TextEdit with a file of its own: saving that needs no question, and nobody has to ask TextEdit for its text.
  const page = join(out, `${name}.txt`);
  writeFileSync(page, "\n");
  run("open", ["-a", "TextEdit", page]);
  const front = () => run("sh", ["-c", "lsappinfo info -only bundleid \"$(lsappinfo front)\""]).split("=").at(-1).replaceAll('"', "");
  for (const until = now() + 30_000; front() !== "com.apple.TextEdit"; await sleep(200)) if (now() > until) return { why: `TextEdit did not come to the front (${front()} is there)` };
  await sleep(1000);
  const keys = spawn("osascript", ["-l", "JavaScript", join(here, "typist-mac.js"), typed, stop], { stdio: "inherit" });
  const lostFront = [];
  let watching = true;
  const watch = (async () => {
    for (let was = true; watching; await sleep(30)) {
      const is = front();
      const still = is === "com.apple.TextEdit";
      if (was && !still) lostFront.push({ at: now(), to: is });
      was = still;
    }
  })();
  return {
    why: null,
    async end() {
      writeFileSync(stop, "");
      watching = false;
      await watch;
      if (!(await file(typed, 20_000))) { keys.kill(); return { text: "", times: [] }; }
      run("open", ["-a", "TextEdit", page]);
      await sleep(1000);
      // The keys that were typed come before this one. A slow machine needs its time for all of them.
      const saved = () => statSync(page).mtimeMs;
      const before = saved();
      run("osascript", ["-e", 'tell application "System Events" to keystroke "s" using command down']);
      for (const until = now() + 30_000; saved() === before && now() < until; ) await sleep(200);
      await sleep(1500);
      return { text: readFileSync(page, "utf8"), times: JSON.parse(readFileSync(typed, "utf8")), lostFront };
    }
  };
}

/** Puts the computer's clock on by so many hours. */
function putClock(hours) {
  if (!mac) powershell("-Command", `Set-Date -Adjust ([TimeSpan]::FromHours(${hours})) | Out-Null`);
  else run("sudo", ["-n", "date", "-f", "%s", String(Math.round(Date.now() / 1000) + hours * 3600)]);
}
/** Nobody puts it right behind our back. */
function clockIsOurs(ours) {
  try {
    if (mac) run("sudo", ["-n", "systemsetup", "-setusingnetworktime", ours ? "off" : "on"]);
    else powershell("-Command", `${ours ? "Stop" : "Start"}-Service w32time -ErrorAction SilentlyContinue`);
  } catch { /* It is read back below, and that decides. */ }
}

/** One of the two programs that see and change the screen. */
let screenTool = null;
function screen(what, ...values) {
  if (!mac) return answer(powershell("-File", join(here, "screen-windows.ps1"), `-${what[0].toUpperCase()}${what.slice(1)}`, ...(what === "set" ? [values.join("x")] : values.map(String))));
  if (!screenTool) run("swiftc", ["-O", "-o", (screenTool = join(out, "screen-mac")), join(here, "screen-mac.swift")]);
  return answer(run(screenTool, [what, ...values.map(String)]));
}

/** A picture of the place where the call window stands, and of nothing else. Null when it was not taken; why is in the log. */
function picture(pid, { place: [x, y], size: [wide, high], scale = 1 }, name) {
  const to = join(out, name);
  try {
    if (mac) run("screencapture", ["-x", `-R${[x, y, wide, high].map((n) => Math.round(n / scale)).join(",")}`, to]);
    else powershell("-File", join(here, "screen-windows.ps1"), "-Picture", String(pid), "-To", to);
    return existsSync(to) ? name : null;
  } catch (error) {
    console.log(`  no picture: ${error.message}`);
    return null;
  }
}

/** The sizes this screen has that are no smaller than the smallest one we promise, from small to large. */
const sizes = () => screen("modes").filter(([wide, high]) => wide >= 1024 && high >= 700).sort((a, b) => a[0] * a[1] - b[0] * b[1]);

/** The window goes to the far corner of the screen. Its own program sees that as somebody dragging it. */
function toCorner(pid) {
  if (!mac) return void screen("corner", pid);
  run("osascript", ["-e", `tell application "System Events" to tell (first process whose unix id is ${pid})
    repeat with one in windows
      set {wide, high} to size of one
      if wide ≥ 800 and high ≥ 500 then set position of one to {4000, 4000}
    end repeat
  end tell`]);
}


const later = promisify(execFile);
const laterPowershell = async (...args) => (await later("powershell", ["-NoProfile", "-ExecutionPolicy", "Bypass", ...args])).stdout.trim();

/**
 * Ends the process that draws the window's page: when that was (`at`, 0: none was ended) and which one (`who`). On a Mac the app
 * says which one it is. An older build does not: then all of its pages go at once, which is more than this test asks and takes longer.
 */
async function endPage(pid, lines) {
  const asked = now();
  const tell = (at, who) => {
    console.log(`  ${who}`);
    return { at, who };
  };
  if (mac) {
    const page = lines.map(({ text }) => text.match(/its page is drawn by process (\d+)$/)?.[1]).find(Boolean);
    // This machine is ours alone, so every page's process of the system is the app's or nobody's.
    if (page) run("kill", ["-9", page]);
    else run("sh", ["-c", "pkill -9 -f 'com[.]apple[.]WebKit[.]WebContent' || true"]);
    return tell(asked, page ? `ended: page's process ${page} of app ${pid}` : `ended: every page's process, app ${pid} named none`);
  }
  // PowerShell needs seconds to start and to find them, 18 to 21 on GitHub's Windows 11 on Arm: it says itself when it ended them, by the
  // computer's clock, and the app is heard meanwhile, so that what it says has its own time.
  const { ended, family, there, at } = answer(await laterPowershell("-File", join(here, "computer-windows.ps1"), "-KillPages", String(pid)));
  const about = `${family} processes of app ${pid}, which ${there ? "ran" : "was over"}; the search took ${((now() - asked) / 1000).toFixed(1)} s`;
  if (!ended.length) return tell(0, `no page's process found among ${about}`);
  const when = at + now() - Date.now();
  // The computer's clock may have jumped by hours between the two.
  return tell(when - Math.round((when - now()) / 3_600_000) * 3_600_000, `ended: page's process ${ended.join(", ")} among ${about}`);
}

/** MB of the app and of the processes that draw its pages. `top`, because `vmmap` holds a program still while it counts: a freeze. */
function memory(pid) {
  if (!mac) return answer(powershell("-File", join(here, "computer-windows.ps1"), "-Memory", String(pid)));
  const all = run("top", ["-l", "1", "-stats", "pid,mem"]);
  const mb = (one) => {
    const [, size, unit] = all.match(new RegExp(`^${one}\\s+(\\d+)([KMG])`, "m")) ?? [];
    return size ? Number(size) * { K: 1 / 1024, M: 1, G: 1024 }[unit] : 0;
  };
  const pages = run("sh", ["-c", "pgrep -f 'com[.]apple[.]WebKit[.]WebContent' || true"]).split("\n").filter(Boolean);
  return { app: mb(pid), page: pages.reduce((sum, one) => sum + mb(one), 0) };
}

// The setup screen of GitHub's Windows 11 lies in front of everything, and the search after it: no person types with them there.
if (!mac) spawnSync("taskkill", ["/F", "/IM", "WWAHost.exe", "/IM", "SearchHost.exe", "/IM", "StartMenuExperienceHost.exe"], { stdio: "ignore" });

/** The bytes of all sound files of the test's recording at this moment. The app keeps them in a folder with its own number. */
function recorded(pid) {
  try {
    const folder = join(tmpdir(), `echoledger-smoke-${pid}`, "call-window");
    return readdirSync(folder).reduce((sum, name) => sum + statSync(join(folder, name)).size, 0);
  } catch { return null; }
}

/** Where every thread of a program stands, as Windows' own debugger sees it. It only looks, and lets the program go on. */
function threads(pid, path) {
  const debuggers = ["arm64", "x64"].map((one) => `C:\\Program Files (x86)\\Windows Kits\\10\\Debuggers\\${one}\\cdb.exe`).filter(existsSync);
  if (!debuggers.length) return "this machine has no debugger";
  const seen = spawnSync(debuggers[0], ["-pv", "-p", String(pid), "-c", ".symfix; .reload; ~0kc 60; ~*kc 30; qd"], { encoding: "utf8", timeout: 240_000, maxBuffer: 1 << 26 });
  writeFileSync(path, `${seen.stdout ?? ""}\n${seen.stderr ?? ""}\n${seen.error ?? ""}`);
  return seen.error ? `the debugger did not end: ${seen.error.code}` : "written";
}

/** Two pictures of the window three seconds apart: whether nothing in it had changed (null: there was no picture). */
async function twoPictures(call, name) {
  const one = async (which) => { const file = picture(call.pid, standing(call.lines).at(-1), `${name}-${which}.png`); return file && readFileSync(join(out, file)); };
  const first = await one("a");
  await sleep(3000);
  const second = await one("b");
  return first && second ? first.equals(second) : null;
}

/** The window stands for --minutes; its page's process is ended ten minutes before the end (a third of a shorter run). */
async function forHours(name, more = [], picturesEvery = 0) {
  const all = Number(options.minutes);
  const minutes = all - Math.min(10, Math.floor(all / 3));
  const call = smoke(program, ["--stands", String(all * 60), ...more], (all * 60 + 600) * 1000, { quiet: true });
  const [rows, pictures] = [[], []];
  let [over, ended, after] = [false, { at: 0, who: "" }, null];
  call.ended.then(() => (over = true));
  const open = await call.said(OPEN);
  for (let minute = 1; open && minute < all && !over; minute++) {
    while (!over && now() < open + minute * 60_000) await sleep(500);
    if (over) break;
    try { rows.push({ minute, ...memory(call.pid) }); } catch (error) { console.log(`  minute ${minute}: the memory was not read: ${error.message}`); }
    const row = rows.at(-1);
    if (row?.minute === minute && (minute <= 10 || minute % 10 === 0)) console.log(`  minute ${minute}: app ${row.app.toFixed(1)} MB, page ${row.page.toFixed(1)} MB`);
    if (picturesEvery && minute < minutes && (minute % picturesEvery === 0 || minute === minutes - 1)) pictures.push({ minute, same: await twoPictures(call, name) });
    if (minute === minutes) {
      // The first look came some seconds after the window: so the whole time counts.
      await sleep(10_000);
      ended = await endPage(call.pid, call.lines);
      await sleep(20_000);
      if (picturesEvery && !over) after = { same: await twoPictures(call, name) };
    }
  }
  const ran = await call.ended;
  writeFileSync(join(out, `${name}.json`), JSON.stringify({ memory: rows, pictures, ended, after, said: ran.lines.filter(({ text }) => !/\bstands \{/.test(text)), stands: standing(ran.lines) }));
  return { ran, rows, minutes, ...ended, pictures, after };
}

/** Every processor kept busy by programs beside the app, until `free` is called. */
function keepBusy() {
  const burners = Array.from({ length: availableParallelism() * 2 }, () => spawn(process.execPath, ["-e", "for (;;) Math.sqrt(Math.random())"], { stdio: "ignore" }));
  return { free: () => burners.forEach((one) => one.kill("SIGKILL")) };
}

/**
 * What a person sees of the two windows, in pictures one after the other: WebView2 has a page of its own for a mistake, and nobody
 * may see it. One that is off the screen has none. The app is heard meanwhile: a picture takes seconds on a busy computer.
 */
async function picturesOf(call, name, done) {
  for (let nth = 1; nth <= 8 && !done(); nth++) {
    const which = nth % 2 ? "bar" : "window";
    await laterPowershell("-File", join(here, "screen-windows.ps1"), which === "bar" ? "-Bar" : "-Picture", String(call.pid), "-To", join(out, `${name}-${nth}-${which}.png`))
      .catch((error) => console.log(`  no picture ${nth} of the ${which}: ${/The [^.\r\n]* is not on the screen/.exec(error.message)?.[0] ?? error.message.split(/\r?\n/)[0]}`));
    await sleep(1_000);
  }
}

/**
 * The app does something to its own windows on a busy computer (the words of each round say what), and is watched for a little more
 * than a minute after it. `busyFrom`: the computer is busy only from this line of the app on.
 */
async function toItself(how, rounds, { seconds, busyFrom = null }) {
  const [watched, tries] = [70_000, []];
  for (const [round, ...more] of rounds) {
    let busy = busyFrom ? null : keepBusy();
    let [measuring, call] = [0, null];
    const sound = [];
    try {
      call = smoke(program, ["--stands", String(seconds), "--slow", "4", ...more], 900_000, { quiet: true });
      measuring = setInterval(() => { const bytes = recorded(call.pid); if (bytes !== null) sound.push({ at: now(), bytes }); }, 5_000);
      if (busyFrom && (await call.said(busyFrom)) !== null) busy = keepBusy();
      const at = await call.said(DONE);
      if (at === null) {
        const { lines } = await call.ended;
        tries.push({ how, round, words: lines.findLast(({ text }) => /not done|failed/.test(text))?.text ?? "it was never done" });
        continue;
      }
      let over = false;
      call.ended.then(() => (over = true));
      const seen = mac ? null : picturesOf(call, `${how}-${round}`, () => over || now() > at + watched - 10_000);
      while (!over && now() < at + watched) await sleep(250);
      await seen;
      tries.push({ how, round, ...stoodAfter(call.lines, { at, end: Math.min(now(), at + watched) }), sound: grown(sound, at) });
      // One that stands still is asked where, before anything is made easier for it.
      if (!over && !mac && tries.at(-1).silent > 30_000) console.log(`  where it stands: ${threads(call.pid, join(out, `threads-${how}-${round}.txt`))}`);
      busy?.free();
      const spoke = () => standing(call.lines).at(-1)?.at > now() - 5_000;
      for (const until = now() + 60_000; !over && !spoke() && now() < until; ) await sleep(250);
      const ended = over || spoke() ? await call.ended : null;
      tries.at(-1).recording = ended?.lines.findLast(({ text }) => /recording ran through|call window failed/.test(text))?.text ?? null;
    } catch (error) {
      // One round that breaks takes no other one with it.
      tries.push({ how, round, words: `the test itself broke: ${error.message}` });
    } finally {
      clearInterval(measuring);
      busy?.free();
      await endAll();
      console.log(`  ${how} ${round}: ${JSON.stringify(tries.at(-1))}`);
      writeFileSync(join(out, `${how}-${round}.json`), JSON.stringify(call?.lines ?? []));
      writeFileSync(join(out, `sound-${how}-${round}.json`), JSON.stringify(sound));
    }
    await sleep(2_000);
  }
  return tries;
}

const tests = {
  async again() {
    // It is given up while the computer is calm, in a few seconds; the press comes when it is busy.
    const tries = await toItself("again", [1, 2, 3, 4, 5].map((round) => [round, "--again"]), { seconds: 210, busyFrom: /the window was given up after/ });
    return itself(tries, { kept: !mac });
  },

  async browser() {
    if (mac) return { result: "passed", words: "nothing was tested: on a Mac no process stands under every window" };
    return itself(await toItself("browser", [1, 2, 3, 4, 5].map((round) => [round, "--browser", ...(round % 2 ? [] : ["--closed"])]), { seconds: 100 }));
  },

  stuck() {
    return tests.back([1, 2, 3, 4, 5].map((round) => ["busy", round]));
  },

  async changes() {
    return changes(await smoke(program, ["--changes"]).ended);
  },

  async long() {
    const { ran, rows, minutes, at, who } = await forHours("long");
    return worse(long(upTo(ran, at || Infinity), rows.filter(({ minute }) => minute < minutes), { minutes }), killed(ran, at, who, { all: true }));
  },

  async unwatched() {
    const { ran, rows, ...more } = await forHours("unwatched", ["--unwatched", "--seen"], 10);
    return unwatched(ran, rows, more);
  },

  async many() {
    const results = [];
    for (const lines of [3_000, 5_400]) {
      const call = smoke(program, ["--stands", mac ? "30" : "75", "--before", String(lines)], 600_000, { quiet: true });
      const { at, who } = (await stands(call, 3)) ? await endPage(call.pid, call.lines) : { at: 0 };
      const ran = await call.ended;
      writeFileSync(join(out, `many-${lines}.json`), JSON.stringify({ at, who, lines: ran.lines }));
      results.push(killed(ran, at, who, { all: true }));
    }
    return worse(...results);
  },

  async killed() {
    // Windows on Arm needs about 20 s to find the process: the window stands long enough to be seen afterwards.
    const call = smoke(program, ["--stands", mac ? "20" : "60"]);
    const { at, who } = (await stands(call, 3)) ? await endPage(call.pid, call.lines) : { at: 0 };
    return killed(await call.ended, at, who);
  },

  async screen() {
    const all = sizes();
    const small = all[0];
    const large = all.findLast(([wide, high]) => wide > small[0] && high > small[1]);
    if (!large) return { result: "not measured", words: `this screen has no two sizes to go between (${all.map((s) => s.join("×")).join(", ") || "none"})` };
    screen("set", ...large);
    await sleep(2000);
    const call = smoke(program, ["--stands", "30"]);
    let at = 0;
    try {
      if (await stands(call, 2)) {
        toCorner(call.pid);
        await sleep(3000);
        at = now();
        screen("set", ...small);
      }
      return smaller(await call.ended, at);
    } finally {
      screen("set", ...large);
    }
  },

  async narrow() {
    const all = sizes();
    const [small, large] = [all.find(([wide]) => wide === 1024), all.at(-1)];
    if (!small) return { result: "not measured", words: `this screen cannot be 1024 wide (${all.map((s) => s.join("×")).join(", ") || "none"})` };
    screen("set", ...small);
    try {
      await sleep(2000);
      const letters = 200;
      const both = [];
      for (const [lang, more] of [["en", []], ["ur", ["--urdu"]]]) {
        // Eight kinds of lines, one every 2 s: all of them have stood in it.
        const call = smoke(program, ["--stands", "24", "--letters", String(letters), "--seen", ...more]);
        const taken = (await stands(call, 17)) ? picture(call.pid, standing(call.lines).at(-1), `narrow-${lang}.png`) : null;
        both.push({ lang, ...narrow(await call.ended, { letters, picture: taken, lang }) });
      }
      // The worse of the two is the answer, and both say theirs.
      const worst = ["FAILED", "not measured", "passed"].find((result) => both.some((one) => one.result === result));
      return { result: worst, words: both.map(({ lang, result, words }) => `${lang} ${result}: ${words}`).join(" · ") };
    } finally {
      screen("set", ...large);
    }
  },

  async busy() {
    const [workers, slow] = [availableParallelism() * 2, 4];
    const burners = Array.from({ length: workers }, () => spawn(process.execPath, ["-e", "for (;;) Math.sqrt(Math.random())"], { stdio: "ignore" }));
    try {
      const own = await smoke(program, ["--slow", String(slow)], 600_000).ended;
      const held = busy(own, { workers, slow });
      // What went wrong without lines is the answer. Else the same with them.
      if (held.result === "FAILED") return held;
      return busy(own, { workers, slow }, await smoke(program, ["--stands", "30", "--slow", String(slow)], 600_000).ended);
    } finally {
      burners.forEach((one) => one.kill("SIGKILL"));
    }
  },

  async back(rounds = [["busy", 1], ["clock", 1], ["busy", 2], ["clock", 2], ["busy", 3]]) {
    const [workers, watched, tries] = [availableParallelism() * 2, 60_000, []];
    for (const [how, round] of rounds) {
      const burners = how === "busy" ? Array.from({ length: workers }, () => spawn(process.execPath, ["-e", "for (;;) Math.sqrt(Math.random())"], { stdio: "ignore" })) : [];
      let [over, off] = [false, 0];
      const move = async (hours) => { if (mac) putClock(hours); else await laterPowershell("-Command", `Set-Date -Adjust ([TimeSpan]::FromHours(${hours})) | Out-Null`); off += hours; };
      let [jumping, heard, measuring] = [null, null, 0];
      const sound = [];
      try {
        const call = (heard = smoke(program, ["--stands", "300", "--slow", "4"], 900_000, { quiet: true }));
        measuring = setInterval(() => { const bytes = recorded(call.pid); if (bytes !== null) sound.push({ at: now(), bytes }); }, 5_000);
        call.ended.then(() => (over = true));
        if (!(await stands(call, 3))) { tries.push({ how, round, result: "not measured", words: "the window did not stand" }); continue; }
        if (how === "clock") {
          clockIsOurs(true);
          jumping = (async () => { while (!over) { await move(off ? -1 : 1); for (const until = now() + 8_000; !over && now() < until; ) await sleep(100); } })().catch((error) => console.log(`  the clock was not moved: ${error.message}`));
        }
        // On a Mac the app names its page's process once, at the beginning: one ending is all there.
        for (let nth = 1; nth <= (mac ? 1 : 2) && !over; nth++) {
          const before = standing(call.lines).at(-1);
          const { at, who } = await endPage(call.pid, call.lines);
          let seen = null;
          while (at && !over) {
            seen = cameBack(call.lines, { at, before });
            if (seen.after !== null || now() > at + watched) break;
            await sleep(100);
          }
          tries.push({ how, round, nth, ...(seen ?? { result: "not measured", words: who }) });
          if (seen?.silent) {
            // The app itself said nothing for a whole minute. Does it go on once the computer is free, and is the recording whole?
            const free = now();
            burners.forEach((one) => one.kill("SIGKILL"));
            const spoke = () => standing(call.lines).find((one) => one.at > free);
            while (!over && !spoke() && now() < free + 60_000) await sleep(100);
            const again = spoke();
            tries.at(-1).sound = grown(sound, at);
            if (!again && !over && !mac) console.log(`  where it stands: ${threads(call.pid, join(out, `threads-${how}-${round}.txt`))}`);
            const ended = again ? await call.ended : null;
            Object.assign(tries.at(-1), { again: again ? again.at - free : null, recording: ended?.lines.findLast(({ text }) => /recording ran through|call window failed/.test(text))?.text ?? null });
          }
          console.log(`  ${how} ${round}.${nth}: ${JSON.stringify(tries.at(-1))}`);
          if (seen?.after == null) break;
          await sleep(3_000);
        }
      } catch (error) {
        // One round that breaks takes no other one with it.
        tries.push({ how, round, result: "not measured", words: `the test itself broke: ${error.message}` });
        console.log(`  ${how} ${round}: ${error.message}`);
      } finally {
        over = true;
        clearInterval(measuring);
        await jumping;
        writeFileSync(join(out, `back-${how}-${round}.json`), JSON.stringify(heard?.lines ?? []));
        writeFileSync(join(out, `sound-${how}-${round}.json`), JSON.stringify(sound));
        if (off) putClock(-off);
        if (how === "clock") clockIsOurs(false);
        burners.forEach((one) => one.kill("SIGKILL"));
        await endAll();
      }
      writeFileSync(join(out, "back.json"), JSON.stringify(tries));
      await sleep(2_000);
    }
    return back(tries);
  },

  async shared() {
    // A small window that anybody may see stands beside the call window, and the size GitHub's screens begin with has no room for
    // both. Asked before the window stands: on a Mac that also compiles the tool, and that takes longer than the window stands.
    const large = sizes().at(-1);
    if (large) screen("set", ...large);
    await sleep(2000);
    const call = smoke(program, ["--stands", "20"]);
    const pictures = (await stands(call, 2)) ? screen("shared", call.pid) : [];
    const ran = await call.ended;
    writeFileSync(join(out, "shared.json"), JSON.stringify(pictures));
    return shared(ran, pictures);
  },

  async plain() {
    const ran = await smoke(program).ended;
    return appHeld(ran) ?? { result: "passed", words: "the app's own test of its call window" };
  },

  async alone() {
    const somebody = await typist("alone");
    if (somebody.why) return { result: "not measured", words: somebody.why };
    await sleep(60_000);
    return alone(await somebody.end());
  },

  async typing() {
    const somebody = await typist();
    if (somebody.why) return { result: "not measured", words: somebody.why };
    await sleep(1000);
    const ran = await smoke(program).ended;
    const typed = await somebody.end();
    writeFileSync(join(out, "typing.json"), JSON.stringify({ lines: ran.lines, ...typed }));
    return typing(ran, typed);
  },

  async clock() {
    clockIsOurs(true);
    let off = 0;
    /** The clock an hour on for eight seconds, and how far off it really was each time. */
    const jump = async () => {
      const jumps = [];
      putClock(1);
      off = 1;
      for (let i = 0; i < 40; i++) {
        jumps.push({ at: now(), hours: (Date.now() - now()) / 3_600_000 });
        await sleep(200);
      }
      putClock(-1);
      off = 0;
      return jumps;
    };
    try {
      const call = smoke(program);
      let jumps = [];
      if (await call.said(OPEN)) {
        await sleep(1000);
        jumps = await jump();
      }
      const own = await call.ended;
      const held = clock(own, jumps);
      if (held.result === "FAILED") return held;
      // Once more with lines in the window. The jump comes with some of them there, and more come after it.
      const lines = smoke(program, ["--stands", "26"]);
      const during = (await stands(lines, 3)) ? await jump() : [];
      return clock(own, jumps, { run: await lines.ended, jumps: during });
    } finally {
      if (off) putClock(-off);
      clockIsOurs(false);
    }
  }
};

const machine = mac ? `macOS ${run("sw_vers", ["-productVersion"])} (${run("uname", ["-m"])})` : `Windows ${release()} (${process.env.PROCESSOR_ARCHITECTURE})`;
const results = [];
for (const name of options.only.split(",")) {
  console.log(`::group::${name}`);
  let result;
  try {
    result = await tests[name]();
  } catch (error) {
    // A program that ended without a word was ended: then only its signal says why.
    const why = error.status !== undefined ? ` (${error.signal ?? `code ${error.status}`}${error.stderr?.trim() ? `: ${error.stderr.split(/^At .*:\d+ char:\d+/m)[0].trim().replace(/\s+/g, " ").slice(0, 300)}` : ", without a word"})` : "";
    result = { result: "not measured", words: `the test itself broke: ${error.message.split(/\r?\n/)[0]}${why}` };
    await endAll();
  }
  console.log("::endgroup::");
  results.push({ name, ...result });
  console.log(`${result.result === "passed" ? "" : "::error::"}${name}: ${result.result}: ${result.words}`);
}
writeFileSync(join(out, "results.json"), JSON.stringify({ machine, results }, null, 2));
if (process.env.GITHUB_STEP_SUMMARY) {
  appendFileSync(process.env.GITHUB_STEP_SUMMARY, `### ${machine}\n\n| Test | | |\n|---|---|---|\n${results.map((r) => `| ${r.name} | ${r.result} | ${r.words.replaceAll("|", "\\|")} |`).join("\n")}\n`);
}
process.exit(results.every((r) => r.result === "passed") ? 0 : 1);
