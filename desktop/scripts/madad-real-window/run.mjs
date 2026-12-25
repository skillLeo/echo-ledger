// The window tests (plan 40-QUALITY.md, section 5) in the REAL call window: the built app "EchoLedger Test" on a machine of
// GitHub's, its own test of the call window running (smoke.mjs), and this script doing to the computer what a person or bad
// luck would. MQ-06a's tests (../madad-window-tests) look at the page in a browser; these look at the app.
//
//   node run.mjs --app <EchoLedger Test.app | echoledger-test.exe> --out <folder> [--only plain,typing,clock]
//
// - plain   nothing is done to it: tests 1, 2, 11 (the flag) and 13 (the keyboard) as the app itself measures them
// - typing  test 13: somebody types into another program during all of it, and every number has to arrive
// - clock   test 14: the computer's clock is put an hour on and back during the recording
//
// Made-up sound only, no account and no call. It types and changes the clock, so it runs on a machine of GitHub's and nowhere
// else. Plain Node, no packages.
import { execFileSync, spawn } from "node:child_process";
import { appendFileSync, existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { release } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { now, sleep, smoke } from "./smoke.mjs";
import { app as appHeld, clock, OPEN, typing } from "./verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const mac = process.platform === "darwin";
if (process.env.GITHUB_ACTIONS !== "true" || process.env.RUNNER_ENVIRONMENT !== "github-hosted") {
  console.error("This types into whatever is in front and changes the clock: it runs on a machine of GitHub's only.");
  process.exit(2);
}

const options = { only: "plain,typing,clock" };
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

const tests = {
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
