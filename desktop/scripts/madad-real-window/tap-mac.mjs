// Does a short stop break the computer's sound on a Mac, and what heals it? (27 December 2026: in 2 of 4 real recordings on macOS 26
// the other side was chopped or silent from such a stop on, until the end.) tap-mac.swift takes the sound as the app does, a tone
// plays, and programs are held still for 20 ms to 4 s: the taker itself ("us"), the Mac's sound service with its drivers ("sound"),
// or both. When the tap is broken: does it heal by itself in 5 s, by a new start, by a new device, or only by a new tap and device?
//
//   node tap-mac.mjs --out <folder> [--plan app:3,nodrift:2,heals:2] [--heal io,device,all]     kind and rounds, and what is tried
//   node tap-mac.mjs --out <folder> --here yes                                  on a person's own Mac: only with their yes
//
// No sound is kept, only counted. On a person's own Mac nothing is changed or installed: no password is asked for, only this
// program itself is stopped, the Mac has to be muted, and macOS asks the person for the two permissions.
import { execFileSync, spawn } from "node:child_process";
import { appendFileSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { homedir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { sleep } from "./smoke.mjs";
import { throughTap } from "./verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const options = { plan: "app:3,heals:2", heal: "io,device,all" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
const github = process.env.GITHUB_ACTIONS === "true" && process.env.RUNNER_ENVIRONMENT === "github-hosted";
const run = (file, args, more = {}) => execFileSync(file, args, { encoding: "utf8", stdio: ["pipe", "pipe", "pipe"], ...more }).trim();
const attempt = (file, args) => { try { return run(file, args); } catch { return ""; } };
if (process.platform !== "darwin" || (!github && options.here !== "yes")) {
  console.error("This records the computer's sound: it runs on a machine of GitHub's, or on a Mac whose owner said yes (--here yes).");
  process.exit(2);
}
if (!github && run("osascript", ["-e", "output muted of (get volume settings)"]) !== "true") {
  console.error("A loud tone will play: mute this Mac first.");
  process.exit(2);
}
const out = resolve(options.out);
mkdirSync(out, { recursive: true });
const IDENTIFIER = "com.echoledger.taplook";
const [app, orders, said, log] = [join(out, "TapLook.app"), join(out, "orders.txt"), join(out, "said.jsonl"), join(out, "tries.jsonl")];
const program = join(app, "Contents", "MacOS", "TapLook");

mkdirSync(dirname(program), { recursive: true });
run("swiftc", ["-O", join(here, "tap-mac.swift"), "-o", program]);
writeFileSync(join(app, "Contents", "Info.plist"), `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict><key>CFBundleIdentifier</key><string>${IDENTIFIER}</string><key>CFBundleName</key><string>TapLook</string>
<key>CFBundleExecutable</key><string>TapLook</string><key>CFBundlePackageType</key><string>APPL</string><key>LSUIElement</key><true/>
<key>NSMicrophoneUsageDescription</key><string>A test counts whether sound arrives. Nothing is kept.</string>
<key>NSAudioCaptureUsageDescription</key><string>A test counts whether the computer's sound arrives. Nothing is kept.</string></dict></plist>`);
run("codesign", ["-f", "-s", "-", "-i", IDENTIFIER, app]);

if (github) {
  for (const kind of ["output", "system", "input"]) run("SwitchAudioSource", ["-t", kind, "-s", "BlackHole 2ch"]);
  const requirement = run("sh", ["-c", 'codesign -d -r- "$1" 2>&1', "sh", app]).match(/designated => (.*)/)?.[1];
  const blob = join(out, "requirement.bin");
  run("csreq", ["-r-", "-b", blob], { input: requirement });
  const csreq = readFileSync(blob).toString("hex");
  for (const service of ["kTCCServiceMicrophone", "kTCCServiceAudioCapture"]) {
    const sql = `INSERT OR REPLACE INTO access (service, client, client_type, auth_value, auth_reason, auth_version, csreq, flags) VALUES ('${service}', '${IDENTIFIER}', 0, 2, 2, 1, X'${csreq}', 0)`;
    run("sqlite3", [join(homedir(), "Library", "Application Support", "com.apple.TCC", "TCC.db"), sql]);
    run("sudo", ["-n", "sqlite3", "/Library/Application Support/com.apple.TCC/TCC.db", sql]);
  }
  attempt("killall", ["tccd"]);
  attempt("sudo", ["-n", "killall", "tccd"]);
}

const tone = join(out, "tone.wav");
run(process.execPath, [join(here, "steady.mjs"), tone, "1800"]);
let player = null;
function play() {
  if (player) player.kill("SIGKILL");
  player = spawn("afplay", [tone], { stdio: "ignore" });
  if (github) attempt("sudo", ["-n", "renice", "-n", "-20", "-p", String(player.pid)]);
}

const heard = () => (existsSync(said) ? readFileSync(said, "utf8") : "").split("\n").slice(0, -1).map((line) => JSON.parse(line));
const looks = () => heard().filter((one) => one.blocks !== undefined);
/** The longest time without a block after each new device that was made: that is what the healing costs. */
const costs = () => heard().flatMap((one, at, all) => (one.done ? [Math.max(0, ...all.slice(at + 1, at + 4).filter(({ longest }) => longest !== undefined).slice(0, 2).map(({ longest }) => longest))] : [])).sort((a, b) => a - b);
/** The next `many` looks from now on. */
async function next(many) {
  const from = looks().length + 1;
  for (let waited = 0; looks().length < from + many && waited < 5_000 + many * 1_000; waited += 100) await sleep(100);
  return looks().slice(from, from + many);
}
const how = (some) => throughTap(some, github);
async function order(what) {
  const before = heard().filter((one) => one.done).length;
  appendFileSync(orders, `${what}\n`);
  for (let waited = 0; heard().filter((one) => one.done).length === before && waited < 15_000; waited += 50) await sleep(50);
  return heard().filter((one) => one.done).at(-1)?.ms;
}
const ids = (pattern) => attempt("pgrep", ["-f", pattern]).split("\n").filter(Boolean);
function hold(whom, us, ms) {
  const sound = whom === "us" ? [] : [...attempt("pgrep", ["-x", "coreaudiod"]).split("\n").filter(Boolean), ...ids("Core-Audio-Driver-Service")];
  const all = [...(whom === "sound" ? [] : [String(us)]), ...sound];
  const stop = [program, "--stop", String(ms), all.join(",")];
  return JSON.parse(github ? run("sudo", ["-n", ...stop]) : run(stop[0], stop.slice(1))).stopped;
}

const results = [];
const note = (one) => { appendFileSync(log, `${JSON.stringify(one)}\n`); console.log(`  ${JSON.stringify(one)}`); };
try {
  play();
  await sleep(2_000);
  for (const [kind, rounds] of options.plan.split(",").map((one) => one.split(":"))) {
    console.log(`::group::${kind}, ${rounds} rounds`);
    writeFileSync(orders, "");
    rmSync(said, { force: true });
    writeFileSync(said, "");
    run("open", ["-n", "--stdout", said, "--stderr", join(out, "errors.txt"), app, "--args", orders, "1700", kind]);
    // A person needs a moment to press the two permissions.
    for (let waited = 0; !heard().some((one) => one.ready) && waited < (github ? 20_000 : 90_000); waited += 200) await sleep(200);
    const us = heard().find((one) => one.ready)?.ready;
    const tries = [];
    if (!github) await sleep(15_000);
    const before = us ? how(await next(20)) : "it did not start";
    note({ kind, opened: heard().filter((one) => one.opened || one.error), before });
    if (before === "whole") {
      for (let round = 1; round <= Number(rounds); round++) {
        for (const ms of [20, 60, 150, 400, 1_000, 4_000]) {
          for (const whom of github ? ["us", "sound", "both"] : ["us"]) {
            const from = looks().length;
            const stopped = hold(whom, us, ms);
            await sleep(1_500);
            let seen = await next(4);
            let is = how(seen);
            if (is === "no tone" || is === "no blocks") { play(); await sleep(2_000); is = how((seen = await next(4))); }
            const one = { kind, round, whom, ms, stopped, is, jumps: looks().slice(from).reduce((all, look) => all + look.jumps, 0), jumped: looks().slice(from).reduce((all, look) => all + look.jumped, 0), overloads: looks().slice(from).reduce((all, look) => all + look.overloads, 0) };
            if (is !== "whole") {
              Object.assign(one, { sound: seen.at(-1)?.sound, sizes: seen.at(-1)?.sizes, partly: seen.at(-1)?.partly, whole: seen.at(-1)?.whole });
              const later = how((await next(20)).slice(-4));
              one.heals = later === "whole" ? "by itself" : null;
              for (const what of options.heal.split(",")) {
                if (one.heals) break;
                const took = await order(what);
                await sleep(1_500);
                one[what] = how(await next(4));
                if (one[what] === "whole") Object.assign(one, { heals: what, took });
              }
            }
            tries.push(one);
            note(one);
          }
        }
      }
    }
    appendFileSync(orders, "end\n");
    await sleep(1_000);
    if (us) attempt("kill", ["-9", String(us)]);
    writeFileSync(join(out, `said-${results.length + 1}-${kind}.jsonl`), readFileSync(said));
    const broke = tries.filter(({ is }) => is === "chopped" || is === "silent");
    const cost = costs();
    const count = (some, what) => Object.entries(some.reduce((all, one) => ({ ...all, [what(one)]: (all[what(one)] ?? 0) + 1 }), {})).map(([name, many]) => `${name} ${many}`).join(", ");
    results.push({
      name: `tap, ${kind}`,
      result: before !== "whole" || !tries.length ? "not measured" : broke.length ? "FAILED" : "passed",
      words: before !== "whole" ? `before any stop the computer's sound was: ${before}` : `${broke.length} of ${tries.length} stops broke it${broke.length ? ` (${count(broke, ({ is }) => is)}; stopped ${count(broke, ({ whom, ms }) => `${whom} for ${ms} ms`)}); healed ${count(broke, ({ heals }) => heals ?? "by nothing")}` : ""}${tries.some(({ is }) => is.startsWith("no ")) ? `; not to judge: ${tries.filter(({ is }) => is.startsWith("no ")).length}` : ""}${cost.length ? `; opened anew ${cost.length} times, each time without a block for ${cost[0]} to ${cost.at(-1)} ms, usually ${cost[Math.floor(cost.length / 2)]}` : ""}`
    });
    console.log("::endgroup::");
    console.log(`${results.at(-1).name}: ${results.at(-1).result}: ${results.at(-1).words}`);
  }
} finally {
  player?.kill("SIGKILL");
  attempt("pkill", ["-9", "-x", "TapLook"]);
  rmSync(tone, { force: true });
  writeFileSync(join(out, "results.json"), JSON.stringify({ machine: `macOS ${run("sw_vers", ["-productVersion"])} (${run("uname", ["-m"])})${github ? "" : ", a person's own Mac"}`, results }, null, 1));
}
process.exit(results.length && results.every(({ result }) => result === "passed") ? 0 : 1);
