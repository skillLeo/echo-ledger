// Does the opening of the computer's sound hang when another program has it open too, or opens it at the same moment, or when a question of
// macOS about a permission waits? On 27 December 2026 the app never came back from it on two Macs, each time beside our own test program.
//
//   node two-taps.mjs --out <folder> [--times 40]
//
// Only on a machine of GitHub's: it opens the sound some hundred times, and one part leaves a question of macOS without an answer.
import { execFileSync, spawn } from "node:child_process";
import { appendFileSync, mkdirSync, rmSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { sleep } from "./smoke.mjs";
import { makeTapLook, opened, whereItStands } from "./tap-look.mjs";
import { openings } from "./verdict.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const options = { times: "40" };
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];
if (process.platform !== "darwin" || process.env.GITHUB_ACTIONS !== "true" || process.env.RUNNER_ENVIRONMENT !== "github-hosted") {
  console.error("This runs on a Mac of GitHub's only.");
  process.exit(2);
}
const run = (file, args) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
const attempt = (file, args) => { try { return run(file, args); } catch { return ""; } };
const out = resolve(options.out);
mkdirSync(out, { recursive: true });
for (const kind of ["output", "system", "input"]) run("SwitchAudioSource", ["-t", kind, "-s", "BlackHole 2ch"]);
// Two programs that a person said yes to, and one that was never asked for.
const [one, other, unasked] = [["TapLook", true], ["TapToo", true], ["TapAsks", false]].map(([name, allowed]) => makeTapLook(out, { allowed, name }));
const names = ["TapLook", "TapToo", "TapAsks"];
const none = join(out, "no-orders.txt");
writeFileSync(none, "");
const tone = join(out, "tone.wav");
run(process.execPath, [join(here, "steady.mjs"), tone, "3000"]);
const player = spawn("afplay", [tone], { stdio: "ignore" });

const TIMES = Number(options.times);
/** Openings, and whether macOS let them: every line is kept. When one hangs, where it stands is written down once. */
function opening(what, app, name, args) {
  const lines = [];
  const file = join(out, `${what}-${name}.jsonl`);
  const program = opened(app, ["--opens", ...args.map(String)], file, (line) => {
    lines.push(line);
    if (line.hangs) lines.hungAt ??= Date.now();
    // By its own clock: this script may be busy with writing down where it stands.
    if (line.back) lines.backAt ??= lines.hungAt + line.after - 10_000;
    if (line.hangs && !lines.stood) { lines.stood = true; whereItStands(join(out, `${what}-${name}-stood`), names.flatMap((each) => attempt("pgrep", ["-x", each]).split("\n").filter(Boolean))); }
  });
  return { lines, program, over: async () => {
    const until = Date.now() + TIMES * 3_000 + 240_000;
    while (Date.now() < until && !lines.some((line) => line.over || line.error || line.back === false)) await sleep(200);
    program.end();
    return lines;
  } };
}
const steady = (app, said) => opened(app, [none, "900", "app"], join(out, said), (line) => { if (line.opened || line.error || line.sizes?.length) seen.set(said, { ...seen.get(said), ...line }); });
const seen = new Map();
const windows = () => attempt("osascript", ["-e", 'tell application "System Events" to get {name, name of windows} of (every process whose (count of windows) > 0)']);
/** Presses yes in macOS's own question about a permission, as a person does. What it could press, when it found no yes. */
const sayYes = () => attempt("osascript", ["-l", "JavaScript", "-e", `
  const asks = Application("System Events").processes.whose({ name: "UserNotificationCenter" })[0];
  const inside = (of, deep) => { let all = []; try { all = of.uiElements(); } catch (gone) { return []; } return all.flatMap((one) => [one, ...(deep ? inside(one, deep - 1) : [])]); };
  const buttons = asks.windows().flatMap((window) => inside(window, 8)).filter((one) => { try { return one.role() === "AXButton"; } catch (gone) { return false; } });
  const yes = buttons.find((button) => ["Allow", "OK"].includes(button.name()));
  if (yes) yes.click();
  yes ? "pressed " + "yes" : "no yes among: " + buttons.map((button) => button.name()).join(", ");`]);
/**
 * One program opens the sound without a permission, so macOS asks and waits. Then one that has its permissions opens three times. When it
 * hangs, `then` is done some time later: the asking program ends, or the question gets its answer.
 */
const question = (then) => async (what) => {
  const said = `${what}-asks.jsonl`;
  const asks = steady(unasked.app, said);
  await sleep(8_000);
  const [stands, open] = [!seen.get(said)?.sizes, windows()];
  const program = opening(what, one.app, "TapLook", [3, "alone"]);
  const ends = program.over();
  // The same, and it tries the microphone alone when the tap does not come: is a program that hangs there deaf altogether?
  const rescue = [];
  const tries = opened(other.app, ["--opens", "1", "rescue"], join(out, `${what}-rescue.jsonl`), (line) => rescue.push(line));
  for (let waited = 0; waited < 40_000 && !program.lines.hungAt; waited += 200) await sleep(200);
  let [did, at] = ["nothing", 0];
  if (program.lines.hungAt) {
    await sleep(20_000);
    at = Date.now();
    did = then === "ends" ? (asks.end(), "the asking program was ended") : `the question: ${sayYes() || "could not be pressed"}`;
  }
  const lines = await ends;
  await sleep(3_000);
  if (!stands) lines.push({ error: "macOS asked nothing: the program without a permission heard the sound" });
  const after = lines.backAt && at ? `; ${did}, and it went on ${lines.backAt < at ? `${((at - lines.backAt) / 1000).toFixed(1)} s BEFORE that, by itself` : `${((lines.backAt - at) / 1000).toFixed(1)} s later`}` : at ? `; ${did}, and it did not go on` : "";
  lines.about = `the asking program ${stands ? "waited" : "did not wait"}${after}; it ${seen.get(said)?.sizes ? "hears the sound now" : "never heard a sound"}; windows then: ${open.slice(0, 300)}`;
  if (did !== "the asking program was ended") asks.end();
  for (let waited = 0; waited < 20_000 && !rescue.some((line) => line.rescue || line.rescued !== undefined); waited += 200) await sleep(200);
  tries.end();
  lines.about += `; a program that tries the microphone alone meanwhile: ${JSON.stringify(rescue.filter((line) => !line.opened && !line.ready))}`;
  return [lines];
};

/** Each: its name, how many openings, and what it does; the answer is the lines of each program that opens. */
const cases = [
  ["question-ends", "a program, while macOS asks about another one, until that one ends", 3, question("ends")],
  ["question-yes", "a program, while macOS asks about another one, until somebody says yes", 3, question("yes")],
  ["child", "a program, while one waits that a script started itself", 3, async (what) => {
    const child = spawn(other.program, [none, "900", "app"], { stdio: ["ignore", "pipe", "ignore"] });
    let said = "";
    child.stdout.on("data", (some) => { said += some; });
    await sleep(8_000);
    const lines = await opening(what, one.app, "TapLook", [3, "alone"]).over();
    child.kill("SIGKILL");
    lines.about = `the other program said: ${said.slice(0, 300).replaceAll("\n", " ") || "nothing"}`;
    return [lines];
  }],
  ["alone", "one program alone", TIMES, async (what) => [await opening(what, one.app, "TapLook", [TIMES, "alone"]).over()]],
  ["beside", "a second program, while another one listens all the time", TIMES, async (what) => {
    const first = steady(other.app, `${what}-steady.jsonl`);
    await sleep(5_000);
    const lines = await opening(what, one.app, "TapLook", [TIMES, "alone"]).over();
    first.end();
    return [lines];
  }],
  ["same", "two programs at the same moment", TIMES, (what) => Promise.all([[one, "TapLook"], [other, "TapToo"]].map(([{ app }, name]) => opening(what, app, name, [TIMES, "alone", 1_500]).over()))],
  ["inside", "a second one in the same program, while the first one listens", TIMES, async (what) => [await opening(what, one.app, "TapLook", [TIMES, "inside"]).over()]],
  ["together", "two in the same program at the same moment", TIMES, async (what) => [await opening(what, one.app, "TapLook", [TIMES, "together"]).over()]]
];
const results = [];
try {
  await sleep(2_000);
  for (const [what, words, times, does] of cases) {
    console.log(`::group::${words}`);
    const all = await does(what);
    const judged = all.map((lines) => openings(lines, times));
    const result = ["FAILED", "not measured", "passed"].find((one) => judged.some((each) => each.result === one));
    results.push({ name: words, result, words: judged.map((each) => each.words).join(" · ") + all.map((lines) => (lines.about ? `; ${lines.about}` : "")).join("") });
    all.forEach((lines) => lines.forEach((line) => appendFileSync(join(out, "all.jsonl"), `${JSON.stringify({ what, ...line })}\n`)));
    names.forEach((name) => attempt("pkill", ["-9", "-x", name]));
    attempt("pkill", ["-x", "UserNotificationCenter"]);
    await sleep(2_000);
    // What hung must not spoil the next part.
    const again = await opening(`${what}-after`, one.app, "TapLook", [2, "alone"]).over();
    if (openings(again, 2).result !== "passed") {
      results.at(-1).words += "; the sound service had to be started anew after it";
      attempt("sudo", ["-n", "killall", "-9", "coreaudiod"]);
      await sleep(5_000);
    }
    console.log("::endgroup::");
    console.log(`${words}: ${result}: ${results.at(-1).words}`);
  }
  const block = seen.get("beside-steady.jsonl");
  console.log(`a device like the recording's: ${block ? `${block.rate} a second, blocks of ${block.block} frames, came as ${block.sizes?.join(", ")}` : "not seen"}`);
} finally {
  player.kill("SIGKILL");
  names.forEach((name) => attempt("pkill", ["-9", "-x", name]));
  rmSync(tone, { force: true });
  writeFileSync(join(out, "results.json"), JSON.stringify({ machine: `macOS ${run("sw_vers", ["-productVersion"])} (${run("uname", ["-m"])})`, results }, null, 1));
}
process.exit(results.length === cases.length && results.every(({ result }) => result === "passed") ? 0 : 1);
