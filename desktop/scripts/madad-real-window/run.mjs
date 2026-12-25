// The window tests (plan 40-QUALITY.md, section 5) in the REAL call window: the built app "EchoLedger Test" on a machine of
// GitHub's, its own test of the call window running (smoke.mjs), and this script doing to the computer what a person or bad
// luck would. MQ-06a's tests (../madad-window-tests) look at the page in a browser; these look at the app.
//
//   node run.mjs --app <EchoLedger Test.app | echoledger-test.exe> --out <folder> [--only plain,typing,clock,killed,screen,narrow,busy,shared]
//
// - plain   nothing is done to it: tests 1, 2, 11 (the flag) and 13 (the keyboard) as the app itself measures them
// - typing  test 13: somebody types into another program during all of it, and every number has to arrive
// - clock   test 14: the computer's clock is put an hour on and back during the recording
// - killed  test 2: the process that draws the page is ended, and every line has to come back
// - screen  test 4: the screen gets smaller while the window stands in its far corner
// - narrow  test 9: a screen 1024 wide and letters at 200%, with a picture of the window and its made-up lines to look at
// - busy    test 12: every processor is kept busy
// - shared  test 11: the whole screen is shared, and nobody sees a window that says it is left out
//
// Made-up sound only, no account and no call. It types, changes the clock and the screen's size, and counts the screen's colours
// in memory (screen-mac.swift, screen-windows.ps1), so it runs on a machine of GitHub's and nowhere else. Only the call window's own place is ever kept as a picture (narrow). Plain Node, no packages.
import { execFileSync, spawn } from "node:child_process";
import { appendFileSync, existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { availableParallelism, release } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { answer, endAll, now, sleep, smoke, stands } from "./smoke.mjs";
import { app as appHeld, busy, clock, killed, narrow, OPEN, shared, smaller, standing, typing } from "./verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const mac = process.platform === "darwin";
if (process.env.GITHUB_ACTIONS !== "true" || process.env.RUNNER_ENVIRONMENT !== "github-hosted") {
  console.error("This types into whatever is in front, changes the clock and reads the screen: it runs on a machine of GitHub's only.");
  process.exit(2);
}

const options = { only: "plain,typing,clock,killed,screen,narrow,busy,shared" };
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
async function typist() {
  const [typed, stop, ready] = ["typed.json", "typed-stop", "typed-ready"].map((name) => join(out, name));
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
  const page = join(out, "typed.txt");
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
      run("osascript", ["-e", 'tell application "System Events" to keystroke "s" using command down']);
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

/** Ends the processes that draw the app's pages, and says when that was. */
function killPages(pid) {
  if (mac) {
    const at = now();
    // This machine is ours alone, so every page's process of the system is the app's or nobody's.
    run("sh", ["-c", "pkill -9 -f 'com[.]apple[.]WebKit[.]WebContent' || true"]);
    return at;
  }
  // PowerShell needs seconds to start and to find them: it says itself when it ended them, by the computer's clock.
  const { at } = answer(powershell("-File", join(here, "computer-windows.ps1"), "-KillPages", String(pid)));
  return at + now() - Date.now();
}

const tests = {
  async killed() {
    const call = smoke(program, ["--stands", "20"]);
    const at = (await stands(call, 3)) ? killPages(call.pid) : 0;
    return killed(await call.ended, at);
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
      // Eight kinds of lines, one every 2 s: all of them have stood in it.
      const call = smoke(program, ["--stands", "24", "--letters", String(letters), "--seen"]);
      const taken = (await stands(call, 17)) ? picture(call.pid, standing(call.lines).at(-1), "narrow.png") : null;
      return narrow(await call.ended, { letters, picture: taken });
    } finally {
      screen("set", ...large);
    }
  },

  async busy() {
    const [workers, slow] = [availableParallelism() * 2, 4];
    const burners = Array.from({ length: workers }, () => spawn(process.execPath, ["-e", "for (;;) Math.sqrt(Math.random())"], { stdio: "ignore" }));
    try {
      return busy(await smoke(program, ["--slow", String(slow)], 600_000).ended, { workers, slow });
    } finally {
      burners.forEach((one) => one.kill("SIGKILL"));
    }
  },

  async shared() {
    if (mac) screen("modes"); // Compiled before the window stands: that takes longer than the window does.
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
    const jumps = [];
    let off = 0;
    try {
      const call = smoke(program);
      if (await call.said(OPEN)) {
        await sleep(1000);
        putClock(1);
        off = 1;
        for (let i = 0; i < 40; i++) {
          jumps.push({ at: now(), hours: (Date.now() - now()) / 3_600_000 });
          await sleep(200);
        }
        putClock(-1);
        off = 0;
      }
      return clock(await call.ended, jumps);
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
    result = { result: "not measured", words: `the test itself broke: ${error.message}` };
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
