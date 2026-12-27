// Does a Mac lose pieces of the computer's sound by itself? TapLook (tap-mac.swift) takes the sound as the app does, one tap of every
// program and the microphone in one private device, and does nothing else: nothing is held still, nothing is opened anew. A faint tone
// plays meanwhile, and what never came is counted for each side. It is not the app: it has none of its repairs.
//
//   node listen-mac.mjs --out <new folder> [--minutes 30]               on a machine of GitHub's
//   node listen-mac.mjs --out <new folder> [--minutes 30] --here yes    on a person's own Mac: only with their yes
//
// No sound is kept, only counted. On a person's own Mac nothing is installed or changed: no password is asked for, no sound card is chosen,
// the Mac has to be muted by the person, and macOS asks them for TapLook's own two permissions. While such a question stands, no program
// can open the computer's sound, so never beside a call.
import { execFileSync, spawn } from "node:child_process";
import { existsSync, mkdirSync, rmSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { sleep } from "./smoke.mjs";
import { makeTapLook, opened } from "./tap-look.mjs";
import { listened } from "./verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const options = { minutes: "30" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
const github = process.env.GITHUB_ACTIONS === "true" && process.env.RUNNER_ENVIRONMENT === "github-hosted";
const minutes = Number(options.minutes);
const run = (file, args) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
const no = (why) => { console.error(why); process.exit(2); };
if (process.platform !== "darwin" || (!github && options.here !== "yes")) no("This listens to the computer's sound: on a machine of GitHub's, or on a Mac whose owner said yes (--here yes).");
if (!options.out || existsSync(options.out)) no("--out has to be a new folder.");
if (!(minutes > 0 && minutes <= 240)) no("--minutes: up to 240.");
const isMuted = () => github || run("osascript", ["-e", "output muted of (get volume settings)"]) === "true";
if (!isMuted()) no("A faint tone will play all the time: mute this Mac first.");

const out = resolve(options.out);
mkdirSync(out, { recursive: true });
const [orders, tone] = [join(out, "orders.txt"), join(out, "tone.wav")];
writeFileSync(orders, "");
if (github) for (const kind of ["output", "system", "input"]) run("SwitchAudioSource", ["-t", kind, "-s", "BlackHole 2ch"]);
const { app } = makeTapLook(out, { allowed: github });
run(process.execPath, [join(here, "steady.mjs"), tone, String(minutes * 60 + 300)]);
// The Mac does not go to sleep meanwhile.
spawn("caffeinate", ["-i", "-w", String(process.pid)], { stdio: "ignore" });

const [looks, said] = [[], []];
let [ended, why, player, tap] = [false, null, null, null];
const newest = () => looks.slice(-8);
/** For two seconds the tone came, and nearly nothing of it was missing. */
const comes = () => newest().length === 8 && newest().every(({ frames, silent }) => frames && silent < frames / 20);
let result;
try {
  player = spawn("afplay", ["-v", "0.01", tone], { stdio: "ignore" });
  player.on("close", () => { ended = true; });
  if (github) run("sudo", ["-n", "renice", "-n", "-20", "-p", String(player.pid)]);
  tap = opened(app, [orders, String(minutes * 60 + 280), "app"], join(out, "said.jsonl"), (one) => { if (one.blocks === undefined) said.push(one); else looks.push(one); });
  console.log(github ? "It listens." : "macOS asks two times now, for \"TapLook\": the microphone, and the computer's sound. Press Allow both times.");
  // What was opened before a yes can stay silent, so it is opened once more.
  for (let waited = 1; waited <= 150 && !comes(); waited++) {
    await sleep(1_000);
    if (waited % 20 === 0 && looks.length && !comes()) writeFileSync(orders, "all\n", { flag: "a" });
  }
  if (!comes()) why = `the tone never came through the tap: ${JSON.stringify([...said.slice(-3), ...newest().slice(-1)])}`;
  else {
    looks.length = 0;
    console.log(`It counts for ${minutes} minutes from now on. Leave the sound muted, and change no headset.`);
    for (let second = 1; second <= minutes * 60 && !why; second++) {
      await sleep(1_000);
      if (ended) why = "the tone ended by itself";
      else if (second % 5 === 0 && !isMuted()) why = "the Mac was no longer muted, so the tone was ended";
      if (second % 300 === 0) console.log(`  ${second / 60} minutes`);
    }
  }
  result = why ? { result: "not measured", words: why } : listened([...looks], { minutes });
} catch (error) {
  result = { result: "not measured", words: error.message };
} finally {
  player?.kill("SIGKILL");
  writeFileSync(orders, "end\n", { flag: "a" });
  await sleep(1_500);
  tap?.end();
  rmSync(tone, { force: true });
}
const machine = `macOS ${run("sw_vers", ["-productVersion"])} (${run("uname", ["-m"])})${github ? "" : ", a person's own Mac"}`;
writeFileSync(join(out, "results.json"), JSON.stringify({ machine, minutes, ...result, said }, null, 1));
console.log(`${machine}: ${result.result}: ${result.words}`);
process.exit(result.result === "passed" ? 0 : 1);
