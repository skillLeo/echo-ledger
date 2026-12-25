import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { answer, endAll, now, smoke, stands as stoodTimes } from "./smoke.mjs";
import { arrived, busy, call, callWindow, clock, FIRST, heldStill, killed, manyCalls, moments, shared, smaller, standing, typing } from "./verdict.mjs";

/** The app started at 0, its recording at 1000, its window was open at 1400, and it was done at 9000. */
const lines = [
  { at: 100, text: "smoke test: starting" },
  { at: 1400, text: "smoke test: call window: open 400 ms after the recording started" },
  { at: 9000, text: "smoke test: ok" }
];
const good = { code: 0, lines };
const times = Array.from({ length: 100 }, (_, i) => i * 100);
const numbers = times.map((_, i) => FIRST + i);
const text = (without = []) => numbers.filter((n) => !without.includes(n)).join(" ");

test("the recording's start is worked out from the line of the open window", () => {
  assert.deepEqual(moments(lines), { recording: 1000, open: 1400, end: 9000 });
  assert.equal(moments([lines[0]]), null);
});

test("typing: every number there", () => {
  assert.equal(typing(good, { text: text(), times }).result, "passed");
});

test("typing: one number that went to our window is a failure, with its moment", () => {
  const { result, words } = typing(good, { text: text([FIRST + 12]), times });
  assert.equal(result, "FAILED");
  assert.match(words, /1 of 81 numbers.*200 ms after the recording started/);
});

test("typing: half a number is a missing one", () => {
  assert.equal(typing(good, { text: text().replace("10030", "130"), times }).result, "FAILED");
  assert.deepEqual(arrived("10000 102", [1, 2, 3]).missing.map((m) => m.number), [10001, 10002]);
});

test("typing: what went astray before the recording is said and is no failure", () => {
  const { result, words } = typing(good, { text: text([FIRST + 3, FIRST + 4]), times });
  assert.equal(result, "passed");
  assert.match(words, /2 went astray as the app itself started/);
});

test("typing: numbers in another order are a failure", () => {
  assert.equal(typing(good, { text: text().replace("10050 10051", "10051 10050"), times }).result, "FAILED");
});

test("typing: a program that lost the front between two keys is a failure too", () => {
  const front = (at) => typing(good, { text: text(), times, lostFront: [{ at, to: "echoledger-test" }] }).result;
  assert.equal(front(5000), "FAILED");
  assert.equal(front(500), "passed");
});

test("typing: nothing typed in the call is not a pass", () => {
  assert.equal(typing(good, { text: "10000 10001", times: [10, 20] }).result, "not measured");
  assert.equal(typing({ code: 0, lines: [lines[0], lines[2]] }, { text: text(), times }).result, "not measured");
});

test("the app's own test counts first, in its own words", () => {
  const bad = { code: 12, lines: [...lines.slice(0, 2), { at: 5000, text: "smoke test: call window failed: closing took longer than 2000 ms" }] };
  assert.match(typing(bad, { text: text(), times }).words, /closing took longer/);
  assert.equal(clock(bad, [{ at: 2000, hours: 1 }]).result, "FAILED");
  assert.equal(clock({ code: 0, lines: lines.slice(0, 2) }, [{ at: 2000, hours: 1 }]).result, "FAILED", "ended without its ok");
});

test("clock: only a jump that was really there while the call was recorded counts", () => {
  assert.equal(clock(good, [{ at: 2000, hours: 1 }, { at: 8000, hours: 1 }]).result, "passed");
  assert.equal(clock(good, [{ at: 2000, hours: 0 }]).result, "not measured", "the system put it right at once");
  assert.equal(clock(good, [{ at: 9500, hours: 1 }]).result, "not measured");
  assert.equal(clock(good, []).result, "not measured");
});

const big = { x: 24, y: 24, width: 1000, height: 700, onTop: true };
const looks = (without = []) => Array.from({ length: 20 }, (_, i) => ({ at: i * 5000, windows: without.includes(i) ? [{ ...big, width: 520, height: 84 }] : [big] }));
const recorded = { summary: { failures: [] }, seen: looks(), done: [{ what: "headset out" }], startedAt: 0, endedAt: 95_000 };

test("the call window is neither the main window nor the small bar", () => {
  assert.equal(callWindow([{ ...big, onTop: false }, { ...big, width: 520, height: 84 }]), null);
  assert.equal(callWindow([{ ...big, onTop: false }, big]), big);
});

test("call: a good recording with the window standing", () => {
  assert.equal(call(recorded, { words: "so", needs: ["headset out"] }).result, "passed");
  assert.equal(call({ ...recorded, seen: looks([1, 2]) }, { words: "so" }).result, "passed", "it may take its time to come");
});

/** Fifty calls of 20 s, 5 s apart; the window comes 3 s after each start, and the app's windows are listed every second. */
const fifty = Array.from({ length: 50 }, (_, i) => ({ startedAt: i * 25_000, endedAt: i * 25_000 + 20_000 }));
const watched = (without = [], twice = []) => Array.from({ length: 50 * 25 }, (_, second) => {
  const [n, into] = [Math.floor(second / 25) + 1, second % 25];
  const stands = into >= 3 && into < 21 && !without.includes(n);
  return { at: second * 1000, windows: stands ? Array(twice.includes(n) ? 2 : 1).fill(big) : [{ ...big, onTop: false }] };
});
const summary50 = { calls: 50, failures: [] };

test("many calls: the window comes in each of them, never two at once, and goes again", () => {
  const good = manyCalls({ summary: summary50, calls: fifty, seen: watched() }, 50);
  assert.equal(good.result, "passed", good.words);
  assert.match(good.words, /^50 calls in one run of the app: .* in every one .*, never two at once; .* after 49 of 49/);
  assert.match(manyCalls({ summary: summary50, calls: fifty, seen: watched([7, 31]) }, 50).words, /never came in 2 of 50 calls: 7, 31$/);
  assert.match(manyCalls({ summary: summary50, calls: fifty, seen: watched([], [12]) }, 50).words, /two call windows at once in call 12$/);
});

test("many calls: a window that stays between two calls is told, and is no failure by itself", () => {
  const stays = watched().map((one) => ({ ...one, windows: [big] }));
  assert.match(manyCalls({ summary: summary50, calls: fifty, seen: stays }, 50).words, /after 0 of 49/);
});

test("many calls: fewer than were asked for is a failure, also when the script says nothing else", () => {
  assert.match(manyCalls({ summary: { calls: 12, failures: [] }, calls: fifty.slice(0, 13), seen: watched() }, 50).words, /^only 12 of 50 calls/);
  assert.match(manyCalls({ summary: { calls: 12, failures: ["The app stopped in call 13 of 50."] }, calls: fifty.slice(0, 13), seen: watched() }, 50).words, /^The app stopped in call 13 of 50\. \(12 of 50 calls were made and sent\)$/);
  assert.equal(manyCalls({ summary: null, calls: [], seen: [] }, 50).result, "not measured");
  assert.equal(manyCalls({ summary: summary50, calls: fifty, seen: watched().filter(({ at }) => at < 500_000 || at > 530_000) }, 50).result, "not measured", "nobody looked in call 21");
});

test("call: a window that goes away, or never comes, is a failure", () => {
  assert.match(call({ ...recorded, seen: looks([9]) }, { words: "so" }).words, /not there 1 of 15 times, the first time 45 s/);
  assert.match(call({ ...recorded, seen: looks([...Array(20).keys()]) }, { words: "so" }).words, /never came/);
});

test("call: what the recording's own script found counts, but for what had to happen", () => {
  const summary = { failures: ["mic.wav grew 3.1 s in minute 2.", "The app panicked: x"] };
  assert.match(call({ ...recorded, summary }, { words: "so", expected: (words) => /^mic\.wav grew/.test(words) }).words, /^The app panicked: x$/);
  assert.equal(call({ ...recorded, summary: { failures: summary.failures.slice(0, 1) } }, { words: "so", expected: (words) => /^mic\.wav grew/.test(words) }).result, "passed");
});

/** What soak-*.mjs and .ps1 say of a recording of four minutes, from how much each side grew in each minute and how long it is. */
function said({ grew, silent = [], long }) {
  const failures = grew.flatMap((seconds, i) => (seconds < 50 ? ["mic", "system"].map((side) => `${side}.wav grew ${seconds} s in minute ${i + 1}.`) : []));
  failures.push(...silent.map((minute) => `The microphone side was silent in minute ${minute} (-91 dB over the last 10 s).`));
  if (Math.abs(long - 240.2) > 2) failures.push(`The recording says it is ${long} s long; it recorded for 240.2 s.`, `The Ogg file plays ${long} s; it recorded for 240.2 s.`);
  return call({ ...recorded, summary: { failures } }, { words: "so", expected: heldStill });
}

test("held: the minute that stood still may be missing, and nothing else", () => {
  assert.equal(said({ grew: [60, 10.1, 49.8, 60], long: 180.3 }).result, "passed");
  assert.equal(said({ grew: [60, 10.1, 49.8, 60], silent: [2, 3], long: 240 }).result, "passed", "the minute is counted, as silence");
  assert.match(said({ grew: [60, 10, 0, 0], long: 70 }).words, /^mic\.wav grew 0 s in minute 4\. · system\.wav grew 0 s in minute 4\. · The recording says it is 70 s long/, "it never came back");
  assert.match(said({ grew: [60, 10, 50, 60], silent: [4], long: 180 }).words, /silent in minute 4/, "it came back without a voice");
  assert.equal(said({ grew: [60, 10, 50, 60], long: 160 }).result, "FAILED", "more is missing than that minute");
  assert.equal(said({ grew: [60, 10, 50, 60], long: 250 }).result, "FAILED", "it is longer than it recorded");
  assert.equal(said({ grew: [40, 10, 50, 60], long: 180 }).result, "FAILED", "the first minute was no part of it");
  assert.equal(heldStill("The app stopped during minute 3."), false);
});

test("call: what was not done or not looked at is not a pass", () => {
  assert.equal(call(recorded, { words: "so", needs: ["headset out", "headset in"] }).result, "not measured");
  assert.equal(call({ ...recorded, seen: [] }, { words: "so" }).result, "not measured");
  assert.equal(call({ ...recorded, summary: null }, { words: "so" }).result, "not measured");
});

/** A window that stands for 20 s from second 2 on, with one more line every second. `change` may alter one of its reports. */
function stands(change = () => ({})) {
  const seen = Array.from({ length: 20 }, (_, i) => {
    const at = 2_000 + i * 1_000;
    const one = { shows: "window", pages: 1, visible: true, place: [1000, 400], size: [900, 640], display: [0, 0, 1920, 1080], left_out: "Hidden", page: { lines: i + 1 } };
    return { at, text: `[echoledger] smoke test: stands ${JSON.stringify({ ...one, ...change(at, one) })}` };
  });
  return { code: 0, lines: [{ at: 100, text: "smoke test: starting" }, ...seen, { at: 30_000, text: "[echoledger] smoke test: ok" }] };
}

test("standing: only whole reports are read", () => {
  assert.equal(standing(stands().lines).length, 20);
  assert.deepEqual(standing([{ at: 1, text: "stands {half" }, { at: 2, text: "it stands for 20 s" }]), []);
});

test("killed: the lines are back at once, late, or never", () => {
  const at = 10_500;
  const after = (ms, lines) => stands((t, one) => (t < at ? {} : t < at + ms ? { page: null } : { pages: 2, page: { lines: lines ?? one.page.lines } }));
  assert.equal(killed(after(1_000), at).result, "passed");
  assert.match(killed(after(6_000), at).words, /only after 6500 ms/);
  assert.match(killed(after(1_000, 3), at).words, /never came back/);
});

test("killed: a page that is still the same one proves nothing", () => {
  assert.equal(killed(stands(), 10_500).result, "not measured");
  assert.equal(killed(stands(() => ({ page: { lines: 0 } })), 10_500).result, "not measured");
});

test("smaller: the window moves, stays outside, or is gone", () => {
  const at = 10_500;
  const small = { display: [0, 0, 1280, 720] };
  assert.equal(smaller(stands((t) => (t < at ? {} : { ...small, place: [380, 80] })), at).result, "passed");
  assert.match(smaller(stands((t) => (t < at ? {} : small)), at).words, /still stood partly outside/);
  assert.match(smaller(stands((t) => (t < at ? {} : { ...small, place: [380, 80], visible: t < 18_000 })), at).words, /was gone/);
});

test("smaller: a screen that did not change, and a window that never had to move, prove nothing", () => {
  assert.equal(smaller(stands(), 10_500).result, "not measured");
  assert.equal(smaller(stands((t) => ({ place: [0, 0], display: t < 10_500 ? [0, 0, 1920, 1080] : [0, 0, 1280, 720] })), 10_500).result, "not measured");
});

test("busy: only a build that knows the longer limits counts", () => {
  assert.equal(busy(good, { workers: 8, slow: 4 }).result, "not measured");
  const slow = { code: 0, lines: [{ at: 1, text: "  every limit is 4 times as long: this computer is kept busy on purpose" }, ...lines] };
  assert.equal(busy(slow, { workers: 8, slow: 4 }).result, "passed");
});

test("shared: the window keeps its promise, or stands in the picture", () => {
  const picture = (more) => ({ way: "the new way", control: 1, around: 1, paper: 1, one: 1, ...more });
  assert.equal(shared(stands(), [picture()]).result, "passed");
  assert.equal(shared(stands(), [picture({ paper: 0 })]).result, "passed", "a black box shows nothing of it either");
  const seen = shared(stands(), [picture(), picture({ way: "the old way", paper: 0.02, one: 0.6 })]);
  assert.equal(seen.result, "FAILED");
  assert.match(seen.words, /taken with the old way$/);
  const honest = stands(() => ({ left_out: "Shown" }));
  assert.equal(shared(honest, [picture({ paper: 0, one: 0.6 })]).result, "passed");
  assert.equal(shared(honest, [picture()]).result, "FAILED");
});

test("shared: a picture without the control window is none", () => {
  assert.equal(shared(stands(), [{ way: "a", control: 0, around: 1, paper: 1, one: 1 }]).result, "not measured");
  assert.equal(shared(stands(), [{ way: "a", why: "not allowed" }]).result, "not measured");
  assert.equal(shared(good, [{ way: "a", control: 1, around: 1, paper: 1, one: 1 }]).result, "not measured");
});

test("the app without --stands runs its own test, and that is no pass for these", () => {
  for (const run of [killed(good, 5_000), smaller(good, 5_000)]) assert.match(run.words, /does not keep its window open/);
});

/** A program that says what the app would, one line every 50 ms. `forever`: it does not end by itself. */
function pretend(lines, { forever = false } = {}) {
  const folder = mkdtempSync(join(tmpdir(), "madad-pretend-"));
  const program = join(folder, "app");
  writeFileSync(program, `#!/usr/bin/env node
const lines = ${JSON.stringify(lines)};
const next = () => { if (lines.length) { console.log(lines.shift()); setTimeout(next, 50); } else if (${forever}) setInterval(() => {}, 1000); };
next();
`, { mode: 0o755 });
  return { program, gone: () => rmSync(folder, { recursive: true }) };
}
const line = (pages, lines) => `[echoledger] smoke test: stands ${JSON.stringify({ shows: "window", pages, visible: true, page: { lines } })}`;
// These machines start a program by its first line. Windows does not, and the rules are the same there.
const here = { skip: process.platform === "win32" };

test("from the app's lines to the verdict: the window stands, its page is ended, its lines are back", here, async () => {
  const { program, gone } = pretend([line(1, 1), line(1, 2), line(1, 3), ...Array(8).fill(line(1, 3)), line(2, 3), "[echoledger] smoke test: ok"]);
  try {
    const app = smoke(program, ["--stands", "20"]);
    assert.equal(await stoodTimes(app, 2), true);
    const at = now();
    const verdict = killed(await app.ended, at);
    assert.equal(verdict.result, "passed", verdict.words);
    const short = smoke(program, []);
    assert.equal(await stoodTimes(short, 99), false, "the app ended before");
  } finally { gone(); }
});

test("a test that breaks leaves no app behind", here, async () => {
  const { program, gone } = pretend([line(1, 1)], { forever: true });
  try {
    const app = smoke(program, []);
    assert.equal(await stoodTimes(app, 1), true);
    await endAll();
    assert.equal((await app.ended).code, null);
    assert.throws(() => process.kill(app.pid, 0), { code: "ESRCH" });
    await endAll();
  } finally { gone(); }
});

test("every answer of the Windows tools is one that can be read", () => {
  // The answers are texts put together in C#, in words that JavaScript reads the same way.
  const text = readFileSync(new URL("screen-windows.ps1", import.meta.url), "utf8");
  const answers = [...text.matchAll(/public static string (\w+)\(.*?\n    \}/gs)].flatMap(([body, name]) => [...body.matchAll(/return (.+?);(?=\s|$)/gm)].map(([, made]) => [name, made]));
  assert.deepEqual([...new Set(answers.map(([name]) => name))], ["List", "Resize", "ToCorner", "Count"]);
  const csharp = {
    Join: (between, all) => all.join(between),
    Format: (_, form, ...values) => form.replaceAll(/\{\{|\}\}|\{(\d)[^}]*\}/g, (found, i) => (i === undefined ? found[0] : String(values[i])))
  };
  const read = ([, made]) => answer(new Function("string", "mode", "all", "there", "seen", "around", "CultureInfo", `return ${made}`)(csharp, { Width: 1024, Height: 768 }, ["[1024,768]", "[800,600]"], [0.5, 0.25], [1], [0.99], {}));
  assert.deepEqual(answers.map(read), [[[1024, 768], [800, 600]], [1024, 768], "ok", [{ way: "BitBlt", paper: 0.5, one: 0.25, control: 1, around: 0.99 }]]);
  // Its answer is made in PowerShell: "" is a quotation mark there.
  const ended = readFileSync(new URL("computer-windows.ps1", import.meta.url), "utf8").match(/^ {2}"(\{""pages.*\})"\s*$/m)[1];
  assert.deepEqual(answer(ended.replaceAll('""', '"').replace("$($pages.Count)", "2").replace("$at", "1766671200000")), { pages: 2, at: 1766671200000 });
  assert.throws(() => answer("ok"), /that is no answer: ok/);
});

test("which tests a run makes: by hand, else as build.txt says, else the usual ones", here, () => {
  const folder = mkdtempSync(join(tmpdir(), "which-"));
  const file = join(folder, "build.txt");
  const which = (text, env = {}) => {
    writeFileSync(file, text);
    const ran = spawnSync("sh", [fileURLToPath(new URL("which.sh", import.meta.url)), file], { env: { PATH: process.env.PATH, ...env }, encoding: "utf8" });
    return ran.status === 0 ? ran.stdout.trim().split("\n") : ran.status;
  };
  const usual = ["only=plain,typing,clock,killed,screen,busy,shared", "calls=headset,held,server"];
  try {
    assert.deepEqual(which("ci/madad-desktop-9\n"), usual);
    assert.deepEqual(which("ci/madad-desktop-9\nonly: none\ncalls: fifty\n"), ["only=none", "calls=fifty"]);
    assert.deepEqual(which("ci/madad-desktop-9\r\ncalls: fifty\r\n"), [usual[0], "calls=fifty"]);
    assert.deepEqual(which("ci/madad-desktop-9\ncalls: fifty\n", { CALLS: "long", ONLY: "" }), [usual[0], "calls=long"]);
    assert.equal(which("ci/madad-desktop-9\ncalls: $(id)\n"), 1);
  } finally { rmSync(folder, { recursive: true }); }
});

test("nothing of this starts on anybody's own computer", () => {
  const { GITHUB_ACTIONS, RUNNER_ENVIRONMENT, ...own } = process.env;
  for (const script of ["run.mjs", "call.mjs"]) {
    for (const env of [own, { ...own, GITHUB_ACTIONS: "true" }, { ...own, GITHUB_ACTIONS: "true", RUNNER_ENVIRONMENT: "self-hosted" }]) {
      const ran = spawnSync(process.execPath, [fileURLToPath(new URL(script, import.meta.url)), "--app", "none", "--out", "none"], { env, encoding: "utf8" });
      assert.equal(ran.status, 2, script);
      assert.match(ran.stderr, /on a machine of GitHub's only/);
    }
  }
  // Those that do something to a computer ask for themselves as well, before anything else they do.
  const tools = [["screen-mac.swift", "CGMainDisplayID"], ["screen-windows.ps1", "Add-Type"], ["computer-windows.ps1", "Add-Type"], ["typist-windows.ps1", "Add-Type"], ["typist-mac.js", "Application("], ["headset.swift", "switch "]];
  for (const [script, first] of tools) {
    const text = readFileSync(new URL(script, import.meta.url), "utf8");
    const asks = text.indexOf("github-hosted");
    assert.ok(asks > 0 && asks < text.indexOf(first), script);
    if (!script.startsWith("screen-")) continue;
    assert.match(text.replaceAll(/\r?\n(#|\/\/) /g, " "), /The screen is counted in memory, never saved, never printed, and the test refuses to start outside GitHub \(the owner's screen is never read\)/);
  }
});
