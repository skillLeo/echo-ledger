import assert from "node:assert/strict";
import { execFileSync, spawnSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { allow, theOne } from "./permissions-mac.mjs";
import { answer, endAll, now, smoke, stands as stoodTimes } from "./smoke.mjs";
import { afterQuiet, afterStops, afterYes, alone, arrival, arrived, back, besideSays, bothSides, busy, call, callWindow, cameBack, changes, clock, DONE, FIRST, full, grown, healthy, heldSound, heldStill, holes, itself, killed, linesHeld, listened, long, manyCalls, minutes, missedBeside, moments, narrow, oneSided, openings, ownPart, places, pressedInside, processor, question, shared, smaller, SOUND, soundAfter, standing, stoodAfter, throughTap, tooLittle, typing, unwatched, upTo, worse } from "./verdict.mjs";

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

test("typing: another program that came to the front is named, and ours is a failure", () => {
  const ended = { code: 12, lines: [...lines.slice(0, 2), { at: 5_000, text: "smoke test: call window failed: another app is in front now (process 1516 before, 11408 after)" }] };
  const typed = (...lostFront) => ({ text: text(), times, lostFront });
  const other = typing(ended, typed({ at: 1_970, to: "WindowsTerminal" }));
  assert.equal(other.result, "not measured");
  assert.match(other.words, /^WindowsTerminal came to the front 570 ms after the window opened: a program that is not ours/);
  for (const to of ["EchoLedger Test", "msedgewebview2", "com.echoledger.desktop.test"]) {
    assert.equal(typing(ended, typed({ at: 1_970, to })).result, "FAILED", to);
    assert.equal(typing(ended, typed({ at: 1_970, to: "WindowsTerminal" }, { at: 2_970, to })).result, "FAILED", to);
  }
  assert.equal(typing(ended, typed()).result, "FAILED", "nobody saw which one it was");
  assert.equal(typing({ code: 12, lines: [...lines.slice(0, 2), { at: 5_000, text: "smoke test: call window failed: a gap" }] }, typed({ at: 1_970, to: "WindowsTerminal" })).result, "FAILED");
});

test("itself: the app goes on, the window or its small bar is there within a minute, and the recording is whole", () => {
  assert.match('[echoledger] smoke test:   "Open again" is pressed now', DONE);
  assert.match("[echoledger] smoke test:   the browser process under the windows was ended now", DONE);
  const line = (second, more) => ({ at: 1_000 * second, text: `[echoledger] smoke test: stands ${JSON.stringify({ shows: "window", drawn: true, visible: true, bar: false, ...more })}` });
  const rows = (from, to, more) => Array.from({ length: to - from }, (_, i) => line(from + i, more));
  const away = { drawn: false, visible: false };
  // Pressed at 10 s: the bar stays until the window is there, at 18 s.
  const lines = [...rows(0, 10, { shows: "bar", bar: true, ...away }), ...rows(11, 18, { bar: true, ...away }), ...rows(18, 60)];
  assert.deepEqual(stoodAfter(lines, { at: 10_000, end: 60_000 }), { there: 1_000, window: 8_000, silent: 1_000, bare: 0, built: 0, late: 0 });
  // Nothing at all for a while, then the bar, and never the window.
  const bar = [...rows(11, 40, { ...away }), ...rows(40, 100, { bar: true, ...away })];
  assert.deepEqual(stoodAfter(bar, { at: 10_000, end: 100_000 }), { there: 30_000, window: null, silent: 1_000, bare: 0, built: 0, late: 0 });
  // There, and gone again at the end: that is not there.
  assert.equal(stoodAfter([...rows(11, 20), ...rows(20, 30, away)], { at: 10_000, end: 30_000 }).there, null);
  // It stands still, for good or for a while: the end of the watching counts too.
  assert.equal(stoodAfter(rows(11, 14), { at: 10_000, end: 200_000 }).silent, 187_000);
  assert.equal(stoodAfter([...rows(11, 14), ...rows(60, 70)], { at: 10_000, end: 70_000 }).silent, 47_000);
  assert.equal(stoodAfter([], { at: 10_000, end: 90_000 }).there, null);
  assert.equal(stoodAfter([], { at: 10_000, end: 90_000 }).silent, 80_000);
  const waits = stoodAfter([...rows(11, 14, { drawn: false }), { at: 12_000, text: "[echoledger] the call window's page does not come back by loading it: its window is built anew, the recording goes on" }, ...rows(14, 20)], { at: 10_000, end: 20_000 });
  assert.deepEqual([waits.bare, waits.built], [3, 1]);

  const good = { how: "again", round: 1, there: 1_000, window: 8_000, silent: 1_100, bare: 0, built: 0, late: 0, recording: "[echoledger] smoke test: ok: the recording ran through it all, 150.0 s without a gap" };
  assert.equal(itself([good, { ...good, round: 2 }], { kept: true }).result, "passed");
  assert.match(itself([{ ...good, window: null, late: 2 }]).words, /^all 1 rounds: again 1: there after 1\.0 s, the window not, the longest silence 1\.1 s, 2 times a window was not built in time$/);
  const bad = (more, options) => itself([good, { ...good, round: 2, ...more }], options);
  assert.match(bad({ silent: 61_000 }).words, /^1 of 2 rounds: .* again 2: THE APP SAID NOTHING for 61\.0 s/);
  assert.equal(bad({ silent: 25_000 }).result, "passed", "the building of a window may take 20 s, and then it goes on");
  assert.match(bad({ there: 61_000 }).words, /neither the window nor the small bar for 61\.0 s/);
  assert.match(bad({ there: null }).words, /neither the window nor the small bar is there/);
  for (const recording of [null, "[echoledger] smoke test: call window failed: the recording has a gap"]) assert.match(bad({ recording }).words, /the recording is not whole/);
  for (const more of [{ built: 1 }, { bare: 1 }]) {
    assert.equal(bad(more, { kept: true }).result, "FAILED");
    assert.equal(bad(more).result, "passed", "without its browser process it has to be built");
  }
  // One round that was not measured is no pass, and neither is none.
  assert.equal(itself([good, { how: "again", round: 2, words: "the window did not stand" }]).result, "not measured");
  assert.equal(itself([]).result, "not measured");
});

test("back: when the window is there again with every line, and what is said when it is not", () => {
  const row = (at, more, page = { lines: 3 }) => ({ at, text: `smoke test: stands ${JSON.stringify({ shows: "window", drawn: true, pages: 1, page, ...more })}` });
  const before = { pages: 1, page: { lines: 3 } };
  const gone = { drawn: false };
  const again = (at) => ({ at, text: "[echoledger] the call window's page stopped answering: loaded again, the recording goes on" });
  const lines = [row(900), again(1_500), row(2_100, gone, null), row(3_200, { pages: 2 }, { lines: 1 }), row(4_300, { pages: 2 }, { lines: 4 }), row(5_300, { pages: 2 }, { lines: 4 })];
  assert.deepEqual(cameBack(lines, { at: 1_000, before }), { after: 3_300, notYet: 2_200, shows: "window", silent: false, loads: [500] });
  // The old page is not a new one, and a page that is there without its lines is not back.
  assert.equal(cameBack([row(1_100), row(3_200, { pages: 2 }, { lines: 1 })], { at: 1_000, before }).after, null);
  const never = cameBack([row(900), again(1_500), row(2_100, gone, null), again(21_600), row(60_000, { ...gone, shows: "bar" }, null)], { at: 1_000, before });
  assert.deepEqual(never, { after: null, notYet: 59_000, shows: "bar", silent: false, loads: [500, 20_600] });

  const one = (how, more) => ({ how, round: 1, nth: 1, after: 900, notYet: 0, shows: "window", loads: [100], ...more });
  assert.equal(back([one("busy"), one("clock")]).result, "passed");
  assert.equal(back([one("busy", { after: 8_900, notYet: 7_900 })]).result, "passed", "it may have been in time: a look is a second");
  assert.equal(back([one("busy", { after: 9_100, notYet: 8_100 })]).result, "FAILED");
  assert.equal(back([one("clock", { after: 3_100, notYet: 2_100 })]).result, "FAILED", "the clock does not make a computer slow");
  assert.match(back([one("busy"), { ...one("busy"), ...never }]).words, /^of 2 times 1 it did not come back .* NOT back in 59\.0 s, it shows bar, loaded after 0\.5 s, 20\.6 s$/);
  assert.match(back([{ ...one("busy"), ...never, shows: "window" }]).words, /an empty window/);
  // The app that says nothing at all is not a window that is away.
  const still = cameBack([row(900)], { at: 1_000, before });
  assert.deepEqual(still, { after: null, notYet: 0, shows: null, silent: true, loads: [] });
  const stood = back([{ ...one("busy"), ...still, again: null, recording: null }]);
  assert.equal(stood.result, "FAILED");
  assert.match(stood.words, /busy 1\.1: THE APP ITSELF SAID NOTHING while it was watched, and nothing in the minute after the computer was free/);
  // Its recording is written by another part of the app: its files say whether that went on.
  const looks = (after) => [0, 5, 10, 15, 20, 25, 30].map((s) => ({ at: s * 1_000, bytes: 64_000 * Math.min(s, 15) + after * Math.max(s - 15, 0) }));
  assert.deepEqual(grown(looks(64_000), 15_000), { kept: 1, seconds: 15 });
  assert.deepEqual(grown(looks(0), 15_000), { kept: 0, seconds: 15 });
  assert.equal(grown(looks(0).slice(0, 5), 15_000), null, "one look says nothing");
  assert.match(back([{ ...one("busy"), ...still, again: null, recording: null, sound: grown(looks(0), 15_000) }]).words, /; the recording's files grew at 0% of their speed for 15 s after it/);
  const went = back([{ ...one("busy"), ...still, again: 2_400, recording: "[echoledger] smoke test: ok: the recording ran through it all, 300.1 s without a gap" }]);
  assert.match(went.words, /and went on 2\.4 s after the computer was free \(ok: the recording ran through it all, 300\.1 s without a gap\)/);
  assert.equal(back([{ how: "busy", round: 1, result: "not measured", words: "the window did not stand" }]).result, "not measured");
});

test("full: what is missing in a steady tone is counted, and only a full computer and a real tone count", () => {
  const RATE = 16_000;
  const tone = (seconds) => Int16Array.from({ length: RATE * seconds }, (_, n) => Math.round(9_800 * Math.sin((2 * Math.PI * 440 * n) / RATE)));
  const whole = { heard: true, seconds: 10, holes: 0, longestMs: 0, lostMs: 0, cuts: 0 };
  assert.deepEqual(holes(tone(10), 0, 10 * RATE), whole);
  // Two pieces are silence, as the app writes them; one of 4 ms is cut out, and the rest of the tone moves up.
  const broken = tone(11);
  broken.fill(0, 2 * RATE, 2 * RATE + 160);
  broken.fill(0, 5 * RATE, 5 * RATE + 640);
  broken.copyWithin(7 * RATE, 7 * RATE + 64);
  assert.deepEqual(holes(broken, 0, 10 * RATE), { ...whole, holes: 2, longestMs: 40, lostMs: 50, cuts: 1 });
  assert.deepEqual(holes(broken, 3 * RATE, 4 * RATE), { ...whole, seconds: 1 }, "only the part that is asked for");
  assert.deepEqual(places(broken, RATE, 10 * RATE), [[1, 10], [4, 40]], "and when they stand");
  assert.deepEqual(places(new Int16Array(RATE * 2), 0, 2 * RATE), [[0, 2_000]], "a silent side is one hole");
  // A tone that is quieter, or that a sound card made a little faster, is whole.
  assert.deepEqual(holes(tone(10).map((one) => one / 12), 0, 10 * RATE), whole);
  assert.deepEqual(holes(Int16Array.from({ length: RATE * 10 }, (_, n) => 9_800 * Math.sin((2 * Math.PI * 440.2 * n) / RATE)), 0, 10 * RATE), whole);
  assert.equal(holes(new Int16Array(RATE * 10), 0, 10 * RATE).heard, false);

  const side = (more = {}) => ({ free: whole, full: { ...whole, seconds: 120, ...more } });
  const gone = { holes: 3, longestMs: 40, lostMs: 90 };
  const good = { mic: side(), system: side(), reference: side(), load: 1 };
  assert.equal(full(good).result, "passed");
  const bad = full({ ...good, mic: side(gone) });
  assert.equal(bad.result, "FAILED");
  assert.match(bad.words, /^every processor full \(100%, 2 busy programs each, priority normal, the app's normal\): microphone 3 holes, the longest 40 ms, 90 ms lost in 120 s, the computer's sound no hole in 120 s; the recorder beside it no hole in 120 s\. Computer free: microphone no hole in 10 s/);
  assert.match(full({ ...good, system: side(gone), reference: null }).words, /no recorder stood beside it/);
  assert.equal(full({ ...good, mic: side({ heard: false }) }).result, "FAILED", "a side that is silent then");
  for (const [more, why] of [[{ load: 0.8 }, /not full/], [{ load: NaN }, /not full/], [{ ranks: { app: "normal", load: "high" } }, /no normal ones/], [{ ranks: null }, /no normal ones/], [{ ranks: { app: "below normal", load: "normal" } }, /the app's priority was to be normal/], [{ wanted: "below normal" }, /was to be below normal/], [{ mic: { ...side(), free: { ...whole, heard: false } } }, /no tone/], [{ mic: side(gone), reference: side(gone) }, /may have had holes/]]) {
    const result = full({ ...good, ...more });
    assert.equal(result.result, "not measured");
    assert.match(result.words, why);
  }
});

test("stops: the other side has to be back within two seconds, and the microphone loses only the stop and one opening", () => {
  const RATE = 16_000;
  const quiet = (samples, second, ms) => samples.fill(0, second * RATE, second * RATE + ms * 16);
  const stops = [{ at: 25 * RATE, ms: 301, stood: 301 }, { at: 40 * RATE, ms: 1_002, stood: 602, times: 2 }];
  // The first stop is one, the second one two of 300 ms with 400 ms between them. In the files they stand 200 ms later than the clock says.
  const recording = ({ mic = [[25.2, 300], [40.2, 300], [40.9, 300]], system = [[25.2, 800], [40.2, 1_600]], chopped = false } = {}) => {
    const [ours, theirs] = [0, 1].map(() => Int16Array.from({ length: 60 * RATE }, (_, at) => 8_000 * Math.sin((2 * Math.PI * 440 * at) / RATE)));
    for (const [second, ms] of mic) quiet(ours, second, ms);
    for (const [second, ms] of system) quiet(theirs, second, ms);
    // As on macOS 26: of every 512 frames about 49 have sound, to the end.
    if (chopped) for (let at = 41 * RATE; at < theirs.length; at += 171) theirs.fill(0, at, at + 154);
    return { mic: ours, system: theirs, stops, log: ["the system's sound had stood still for 301 ms; a new tap and device took over after 120 ms"] };
  };
  const judged = (how) => afterStops(recording(how));
  assert.equal(judged().result, "passed", judged().words);
  assert.match(judged().words, /^301 ms: the other side back 500 ms after the stop, the microphone lost 300 ms; 602 ms: the other side back 600 ms after the stop, the microphone lost 600 ms\./);
  assert.equal(judged({ system: [[25.2, 300], [40.2, 300], [40.9, 300]] }).result, "passed", "a Mac on which nothing breaks");
  assert.equal(judged({ chopped: true }).result, "FAILED", "chopped to the end");
  assert.match(judged({ chopped: true }).words, /602 ms: the other side never came back/);
  assert.equal(judged({ system: [[25.2, 800], [40.2, 20_000]] }).result, "FAILED", "silent to the end");
  assert.equal(judged({ system: [[25.2, 2_400], [40.2, 1_600]] }).result, "FAILED", "back too late");
  assert.equal(judged({ mic: [[25.2, 300], [30, 500], [40.2, 300], [40.9, 300]] }).result, "FAILED", "the microphone lost more than the stop and one opening");
  assert.equal(judged({ mic: [[25.2, 300], [26.3, 200], [40.2, 300], [40.9, 300]], system: [[25.2, 1_300], [40.2, 300], [40.9, 300]] }).result, "passed", "opened anew about a second later");
  assert.equal(judged({ mic: [[25.2, 300], [30.2, 200], [40.2, 300], [40.9, 300]], system: [[25.2, 5_200], [40.2, 300], [40.9, 300]] }).result, "FAILED", "after five seconds is too late: a second tap finds it earlier");
  assert.equal(judged({ mic: [[25.2, 300]], system: [[25.2, 800]] }).result, "not measured", "the second one is in no file");
  assert.equal(afterStops({ ...recording(), failures: ["The recording says it is 299 s long; it recorded for 305 s."] }).result, "FAILED", "a wrong length");
  assert.equal(afterStops({ ...recording(), stops: [] }).result, "not measured");
  assert.equal(afterStops({ ...recording(), mic: new Int16Array(60 * RATE) }).result, "not measured", "no tone");
  const broken = recording();
  quiet(broken.system, 10, 50);
  assert.equal(afterStops(broken).result, "FAILED", "a hole before any stop is one too");
  assert.match(afterStops(broken).words, /microphone 0 holes, the other side 1 holes \(no recorder stood beside it\)/);
});

test("stops: a hole before any stop is the machine's own only when the recorder beside the app has it too", () => {
  const RATE = 16_000;
  // The recorder began 15 s before the app: its first sample stands before the app's.
  const begins = -15 * RATE;
  const tone = (seconds, without) => {
    const side = Int16Array.from({ length: seconds * RATE }, (_, at) => 8_000 * Math.sin((2 * Math.PI * 440 * at) / RATE));
    for (const [second, ms] of without) side.fill(0, Math.round(second * RATE), Math.round(second * RATE) + ms * 16);
    return side;
  };
  const stop = [25.2, 300];
  const judged = (mic, recorder, { system = [], both = true } = {}) => afterStops({
    mic: tone(40, [...mic, stop]), system: tone(40, [...system, stop]), stops: [{ at: 25 * RATE, ms: 301, stood: 301 }],
    beside: recorder && { sound: Array.isArray(recorder) ? tone(50, recorder.map(([second, ms]) => [second + 15, ms])) : recorder, begins, both }
  });
  const good = judged([[10, 21]], [[10.3, 21]]);
  assert.equal(good.result, "passed", good.words);
  assert.match(good.words, /Before the stops: microphone 1 holes, 1 of them the recorder beside it has too, the other side 0 holes\. /);
  for (const [recorder, why] of [[[], "it has none"], [[[12, 21]], "it has one two seconds later"], [null, "there was none"], [new Int16Array(50 * RATE), "it heard nothing at all"], [new Int16Array(0), "its file is empty"]]) {
    assert.equal(judged([[10, 21]], recorder).result, "FAILED", why);
  }
  assert.equal(judged([[10, 400]], [[10, 21]]).result, "FAILED", "the app lost much more than the machine");
  assert.equal(judged([[10, 21], [14, 21]], [[10, 21]]).result, "FAILED", "one of two is the app's own");
  // With two sound cards it only hears the microphone's.
  assert.equal(judged([], [[10, 21]], { system: [[10, 21]] }).result, "passed");
  assert.equal(judged([], [[10, 21]], { system: [[10, 21]], both: false }).result, "FAILED");
  // What comes after a stop has the same limits as before, whatever the recorder says.
  assert.equal(judged([[30, 700]], [[30, 700]]).result, "FAILED");
});

test("stops: a later hole of the other side is the machine's own only when the microphone and the recorder beside it have it too", () => {
  const RATE = 16_000;
  const begins = -15 * RATE;
  const tone = (seconds, without) => {
    const side = Int16Array.from({ length: Math.round(seconds * RATE) }, (_, at) => 8_000 * Math.sin((2 * Math.PI * 440 * at) / RATE));
    for (const [second, ms] of without) side.fill(0, Math.round(second * RATE), Math.round(second * RATE) + ms * 16);
    return side;
  };
  const stops = [[25.2, 300], [55.2, 300]];
  // As on macOS 27 on 27 December: one right before the next stop, and a group of them half a minute after one.
  const small = [[54.49, 17], [83, 96], [83.1, 21], [83.4, 15]];
  const judged = ({ mic = small, system = small, recorder = small, both = true } = {}) => afterStops({
    mic: tone(90, [...stops, ...mic]), system: tone(90, [...stops, ...system]),
    stops: [25, 55].map((second) => ({ at: second * RATE, ms: 301, stood: 301 })),
    beside: recorder && { sound: tone(105, [...stops, ...recorder].map(([second, ms]) => [second + 15.14, ms])), begins, both }
  });
  const good = judged();
  assert.equal(good.result, "passed", good.words);
  assert.match(good.words, /^301 ms: the other side back 0 ms after the stop, the microphone lost 310 ms, and 1 later holes the microphone and the recorder beside it have too; 301 ms: the other side back 0 ms after the stop, the microphone lost 439 ms, and 3 later/);
  for (const [how, why] of [
    [{ recorder: [] }, "the recorder has none: the app lost them on both sides"],
    [{ recorder: null }, "no recorder stood beside it"],
    [{ both: false }, "the recorder hears only the microphone's card"],
    [{ mic: [] }, "the microphone has none"],
    [{ mic: [], recorder: [] }, "only the other side has them"],
    [{ recorder: small.map(([second, ms]) => [second - 2, ms]) }, "the recorder has them at another moment"],
    // The other side is really away, though the machine has holes at the same time.
    [{ system: [[54, 700], ...small.slice(1)] }, "away until the next stop, over the machine's hole"],
    [{ system: [small[0], [83, 7_000]] }, "away to the end, from the machine's holes on"],
    [{ system: [small[0], [60, 23_500]] }, "away for 23 s until the machine's holes"],
    [{ system: [...small, [70, 40]] }, "one of its own among them"]
  ]) assert.equal(judged(how).result, "FAILED", why);
  // As on macOS 26 and 27: one hole in both sides at once that the recorder does not have. It is the app's, and the other side was not away.
  const lost = judged({ mic: [[70, 21]], system: [[70, 21]], recorder: [] });
  assert.equal(lost.result, "FAILED");
  assert.match(lost.words, /; 301 ms: the other side back 0 ms after the stop, the microphone lost 321 ms, and later the app lost 21 ms on both sides at once, in 1 holes, which no recorder beside it has\. /);
});

test("slow and hangs: a second tap that needs five seconds, and one that never answers", () => {
  const RATE = 16_000;
  const judged = (listener, { mic = [], system = [], log = [`listener 1: its test asks: ${listener}`], seconds = 50, ...more } = {}) => afterStops({
    ...Object.fromEntries(Object.entries({ mic, system }).map(([name, without]) => {
      const side = Int16Array.from({ length: seconds * RATE }, (_, at) => 8_000 * Math.sin((2 * Math.PI * 440 * at) / RATE));
      for (const [second, long] of [[25.2, 0.3], ...without]) side.fill(0, Math.round(second * RATE), Math.round((second + long) * RATE));
      return [name, side];
    })), stops: [{ at: 25 * RATE, ms: 301, stood: 301 }], log, listener, ...more
  });
  const healed = { mic: [[31, 0.2]], system: [[25.2, 6]] };
  assert.equal(judged("slow", healed).result, "passed", judged("slow", healed).words);
  assert.equal(judged(undefined, healed).result, "FAILED", "six seconds are too long when nothing holds it up");
  assert.equal(judged("slow", { ...healed, system: [[25.2, 7.5]] }).result, "FAILED");

  const gone = { system: [[25.2, 24.8]], failures: ["The computer's-sound side was silent in minute 3 (-120 dB over the last 10 s)."] };
  assert.equal(judged("hangs", gone).result, "passed", judged("hangs", gone).words);
  assert.equal(judged("hangs", { ...gone, mic: [[31, 0.2]] }).result, "FAILED", "the microphone was cut for a guess");
  assert.equal(judged("hangs", { ...gone, log: ["listener 1: its test asks: hangs", "the last opening had not helped, the other side came in pieces, and a second tap heard it: opened anew"] }).result, "FAILED");
  assert.equal(judged("hangs", { ...gone, failures: [...gone.failures, "The microphone side was silent in minute 3 (-120 dB over the last 10 s)."] }).result, "FAILED");
  assert.equal(judged("hangs", { ...gone, failures: ["The recording says it is 299 s long; it recorded for 312 s."] }).result, "FAILED");
  assert.equal(judged("hangs").result, "not measured", "nothing broke, so nothing is shown");
  // After 30 s the person is told that the other side is not heard.
  const longer = { ...gone, seconds: 75, system: [[25.2, 49.8]] };
  assert.match(judged("hangs", longer).words, /^the other side was silent for 50 s, and the person was not told: /);
  assert.equal(judged("hangs", { ...longer, log: ["listener 1: its test asks: hangs", "the other side was silent for 30 s while another app played: the person is told"] }).result, "passed");
  for (const how of ["slow", "hangs"]) assert.match(judged(how, { ...gone, log: [] }).words, /^the app's second tap was not held up: /, "an app that does not know the switch");
});

/** A voice: 0.6 s of sound, 0.4 s of nothing. What `without` names is missing: [second, seconds], and "pieces" keeps half of each block. */
function voice(seconds, without = [], { late = 0, pieces = false } = {}) {
  const RATE = 16_000;
  const side = Int16Array.from({ length: seconds * RATE }, (_, at) => ((at - late) % RATE < 0.6 * RATE && at >= late ? 6_000 * Math.sin((2 * Math.PI * 440 * at) / RATE) + 7 : 0));
  for (const [from, long] of without) for (let at = Math.round(from * RATE); at < (from + long) * RATE; at++) if (!pieces || at % 170 < 85) side[at] = 0;
  return side;
}

test("healthy: a second tap beside a recording that is whole, and short words", () => {
  const RATE = 16_000;
  // 24 rounds of 6 s: the microphone is silent for the first second of each, and three words come after the third one.
  const rounds = Array.from({ length: 24 }, (_, i) => ({ change: (20 + i * 6) * RATE, back: (20.6 + i * 6) * RATE, until: (26 + i * 6) * RATE }));
  const spoken = rounds.flatMap(({ change }) => [3, 4, 5].map((after) => [change + after * RATE, 150]));
  const step = (theirs) => [0, `listener 7: the recording hears the other side too, 150 ms of it, and the listener ${theirs} ms`];
  // Two in each round, as when the microphone goes and comes back; only the second one counts.
  const tap = ({ change, back }, i) => [
    [change + 800, `listener ${2 * i + 1}: a second tap listens beside the recording`], [back - 800, `listener ${2 * i + 1}: closed after 0.4 s, it heard 0 ms of clear sound`],
    [back + 9_000, `listener ${2 * i + 2}: a second tap listens beside the recording`], [back + 40_000, `listener ${2 * i + 2}: closed after 2.1 s, it heard 150 ms of clear sound`]
  ];
  const taps = rounds.flatMap(tap);
  const judged = ({ lines = [...taps, ...rounds.map(() => step(140))], jumps = [], holes: cut = [], without = -1, cutTo = 0, failures = [], loud = 49, ...more } = {}) => {
    const mic = Int16Array.from({ length: 170 * RATE }, (_, at) => Math.round(loud * Math.sin((2 * Math.PI * 660 * at) / RATE)));
    // The tap hears that tone too.
    const system = mic.map((one) => one);
    for (const { change } of rounds) mic.fill(0, change, change + RATE);
    for (const [second, ms] of cut) mic.fill(0, second * RATE, second * RATE + ms * 16);
    spoken.forEach(([at, ms], i) => { for (let n = 0; n < (i === without ? cutTo : ms) * 16; n++) system[Math.round(at) + n] += Math.round(9_000 * Math.sin((2 * Math.PI * 440 * n) / RATE)); });
    return healthy({ mic, system, rounds, words: spoken, lines, jumps: jumps.map(([second, ms]) => [second * RATE, ms]), failures, ...more });
  };
  const good = judged({ failures: ["The microphone side was silent in minute 2 (-59.6 dB over the last 10 s)."] });
  assert.equal(good.result, "passed", good.words);
  assert.match(good.words, /^24 of 24 times the microphone came back, in 24 of these rounds a second tap opened and closed, and it heard 24 times the same as the recording, out of step by 10 ms at most .*; 72 short words, 0 of them missing; the stream was opened anew 0 times; the microphone had 0 holes after its return; its card itself stood still 0 times/);
  const wrong = {
    "a whole recording is cut": { lines: [...rounds.map(() => step(140)), [0, "the system's sound had stood still for 0 ms, the other side came as nothing but silence, and a second tap heard it: opened anew"]] },
    "the microphone has a hole as the second tap opens": { holes: [[22, 5]] },
    "both are out of step": { lines: rounds.map((_, i) => step(i === 9 ? 350 : 140)) },
    "a word is missing": { without: 30 },
    "a word has only its beginning": { without: 30, cutTo: 60 },
    "a wrong length": { failures: ["The recording says it is 199 s long; it recorded for 215 s."] },
    "a microphone that is dead": { failures: ["The microphone side was silent in minute 2 (-120 dB over the last 10 s)."] },
    "the card stands still for each second tap": { jumps: rounds.map(({ change }) => [change / RATE + 2, 12]) }
  };
  for (const [why, how] of Object.entries(wrong)) assert.equal(judged(how).result, "FAILED", why);
  assert.equal(judged({ holes: [[22, 5]], jumps: [[22, 5]] }).result, "passed", "the card had that hole itself");
  assert.equal(judged({ lines: rounds.map(() => step(140)) }).result, "not measured", "nothing says that a second tap opened");
  assert.equal(judged({ lines: [...taps, step(140)] }).result, "not measured", "it hardly ever heard what the recording did");
  const heard = rounds.map(() => step(140));
  assert.equal(judged({ lines: [...taps.slice(0, -2), ...heard] }).result, "not measured", "one round had none after the microphone was back");
  assert.equal(judged({ lines: [...taps.slice(0, -1), ...heard] }).result, "not measured", "the last one never closed");
  // macOS 27 breaks no tap, so the app opens no second one: the rest is judged, and one that opens all the same is a fault.
  const without = judged({ taps: false, lines: [] });
  assert.equal(without.result, "passed", without.words);
  assert.match(without.words, /^24 of 24 times the microphone came back, no second tap on this macOS; 72 short words, 0 of them missing/);
  assert.equal(judged({ taps: false, lines: taps }).result, "FAILED");
  assert.equal(judged({ taps: false, lines: [], holes: [[22, 5]] }).result, "FAILED");
  assert.equal(judged({ taps: false, lines: [], without: 30 }).result, "FAILED");
  assert.equal(judged({ loud: 0 }).result, "not measured");
  assert.equal(judged({ rounds: [] }).result, "not measured");
});

test("pressed: Stop inside a standstill of the sound service", () => {
  const judged = (at, summary = {}) => pressedInside({ summary: summary && { failures: [], uploadedAfterSeconds: 4.1, declaredSeconds: 117.2, recordedSeconds: 120.1, ...summary }, stops: [{ ms: 4_480 }], at, log: [] });
  assert.equal(judged(1_500).result, "passed");
  assert.match(judged(1_500).words, /^Stop was pressed 1\.5 s after the first of the two stops began, and they were over after 4\.5 s; the recording was sent 4\.1 s after it, 117\.2 s long of 120\.1 s/);
  assert.equal(judged(5_000).result, "not measured", "it was over by then");
  assert.equal(judged(-200).result, "not measured");
  assert.equal(judged(NaN).result, "not measured");
  assert.equal(judged(1_500, { failures: ["No upload reached the stand-in within 15 minutes of the stop."] }).result, "FAILED");
  assert.equal(judged(1_500, null).result, "not measured");
  assert.equal(pressedInside({ summary: { failures: [] }, stops: [], at: 1, log: [] }).result, "not measured");
});

test("quiet: the microphone's tone is so faint that it is nobody for the app, and its holes are still seen", () => {
  const RATE = 16_000;
  const tone = (loud, hz) => Int16Array.from({ length: 80 * RATE }, (_, at) => Math.round(loud * Math.sin((2 * Math.PI * hz * at) / RATE)));
  const rounds = [{ quiet: 20 * RATE, at: 25 * RATE, stood: 400, again: 40 * RATE, until: 50 * RATE }];
  const judged = (cut) => {
    const [mic, system] = [tone(49, 660), tone(9_800, 440)];
    for (const [second, long] of [[25.2, 0.4], [40.5, 0.2], ...cut]) mic.fill(0, second * RATE, (second + long) * RATE);
    system.fill(0, 20.1 * RATE, 40.8 * RATE);
    return afterQuiet({ mic, system: system.map((one, at) => (at > 20.1 * RATE && at < 40.8 * RATE ? Math.round(65 * Math.sin(at)) : one)), rounds, failures: ["The microphone side was silent in minute 1 (-59.5 dB over the last 10 s)."] });
  };
  assert.equal(judged([]).result, "passed", judged([]).words);
  assert.equal(judged([[30, 0.2]]).result, "FAILED", "it was cut while nobody spoke");
});

test("a long recording: what only one of its two files has is missing in the other", () => {
  const judged = (mic, system, more = {}) => oneSided(bothSides(mic, system), { minutes: 1, ...more });
  const good = judged(voice(60), voice(60, [], { late: 480 }));
  assert.equal(good.result, "passed", good.words);
  assert.equal(good.words, "60 s of both files compared: the other side was never missing; the microphone was never missing");
  assert.match(bothSides(voice(2), voice(2)), /^a{6}\.{4}a{6}\.{4}$/);

  // It was away between two looks of the hour-long run, which listens to the last ten seconds of each minute.
  const gone = judged(voice(60), voice(60, [[20, 14]]));
  assert.equal(gone.result, "FAILED");
  assert.match(gone.words, /the other side was missing 1 times, together 13\.6 s, at 0\.3 min: 13\.6 s; the microphone was never missing$/);
  assert.match(judged(voice(60, [[20, 14]]), voice(60)).words, /the other side was never missing; the microphone was missing 1 times, together 13\.6 s/);
  assert.equal(judged(voice(60), voice(60, [[20, 14]], { pieces: true })).result, "FAILED", "half of each block is no voice");
  const short = judged(voice(60), voice(60, [[20, 1.5], [40, 0.5]]));
  assert.equal(short.result, "passed", "as soon back as after a stop");
  assert.match(short.words, /missing 2 times, together 2\.0 s, at 0\.3 min: 1\.5 s; 0\.7 min: 0\.5 s;/, "and it is said");

  assert.equal(judged(voice(50), voice(50)).result, "not measured", "a part of it was never read");
  assert.equal(judged(voice(60), new Int16Array(60 * 16_000)).result, "not measured", "one side was never there");
  assert.equal(judged(new Int16Array(60 * 16_000), new Int16Array(60 * 16_000)).result, "not measured");
});

test("witness: whether the sound had stood still before a hole, and whether a second tap had the voice", () => {
  const heard = (one) => Array.from({ length: 240 }, (_, i) => [i / 4, i % 4 === 3 ? "." : one]);
  // How busy the whole computer was: each hole says it, from two seconds before it on.
  const busy = Array.from({ length: 60 }, (_, second) => [second + 0.5, second === 19 ? 97 : 12]);
  const loaded = oneSided(bothSides(voice(60), voice(60, [[20, 14]])), { minutes: 1, load: busy }).words;
  assert.match(loaded, /0\.3 min: \d+\.\d s \(the computer at most 97% busy\)/);
  assert.match(loaded, /the computer was 13% busy, at most 97%/);
  assert.doesNotMatch(oneSided(bothSides(voice(60), voice(60, [[20, 14]])), { minutes: 1 }).words, /busy/);
  const rows = (odd) => Array.from({ length: 240 }, (_, i) => [i / 4, odd(i / 4) ? "m" : i % 8 > 5 ? "." : "a"]);
  assert.match(missedBeside(rows((at) => at >= 30 && at < 33)), /the program beside it missed the other side 1 times itself, together 3\.0 s, the longest 3\.0 s, at 0\.5 min: 3\.0 s/);
  assert.match(missedBeside(rows((at) => at === 30)), /the program beside it never missed the other side itself/, "a quarter of a second is the end of a word");
  const said = (beside) => oneSided(bothSides(voice(60), voice(60, [[20, 14]])), { minutes: 1, beside }).words;
  assert.match(said({ jumps: [[5, 90], [19.6, 31]], heard: heard("a") }), /0\.3 min: 13\.6 s \(the sound had jumped by 31 ms; a second tap had the voice (\d+) of \1 times\); the microphone was never missing; beside it the sound jumped 2 times$/);
  assert.match(said({ jumps: [[5, 90]], heard: heard("m") }), /\(WITHOUT a stop of the sound; a second tap had the voice 0 of \d+ times\)/);
  assert.match(said({ jumps: [], heard: [[1, "a"]] }), /nobody listened beside it then/);
  assert.deepEqual([[0, 0], [12_000, 0], [0, 12_000], [12_000, 12_000], [6_000, 0], [6_000, 6_000]].map(([silent, micSilent]) => besideSays({ frames: 12_000, silent, micSilent })), ["a", "m", "s", ".", "m", "a"]);
});

test("a long recording: each hole of over two seconds is told by the app, and nothing is told where nothing is missing", () => {
  // The other side is gone from 20.0 to 33.6 s and from 45.0 to 46.3 s.
  const letters = bothSides(voice(60), voice(60, [[20, 14], [45, 1.5]]));
  const judged = (lines, some = letters) => oneSided(some, { minutes: 1, lines });
  const was = (at, ms, maybe) => [at, `the other side ${maybe ? "may have been" : "was"} missing for ${ms} ms, nothing of it came`];
  assert.match(judged([was(34.1, 13_600), was(46.6, 1_300)]).words, /; the app told all of the 1 holes of over 2 s; it told 0 where nothing was missing/);
  assert.match(judged([was(34.1, 14_500, true)]).words, /told all of the 1 holes/, "that it may be missing is told too, and a short one need not be");
  const silent = judged([was(46.6, 1_300)]);
  assert.equal(silent.result, "FAILED");
  assert.match(silent.words, /; the app NEVER TOLD 1 of the 1 holes of over 2 s: 0\.3 min/);
  assert.match(judged([was(24, 3_000)]).words, /NEVER TOLD 1 of the 1/, "a line in the middle of it does not tell the rest");
  const good = bothSides(voice(60), voice(60));
  assert.equal(judged([], good).result, "passed");
  const wrong = judged([was(30, 1_200, true)], good);
  assert.equal(wrong.result, "FAILED", "a warning for a pause");
  assert.match(wrong.words, /it told 1 where nothing was missing: 0\.5 min \(1\.2 s\)/);
  assert.equal(judged(undefined, good).words, oneSided(good, { minutes: 1 }).words, "without the app's lines nothing is said of them");
  // As the soak's log has them: what the call test takes from it has to have both.
  for (const line of [was(1, 2_000), was(1, 2_000, true)]) assert.match(line[1], SOUND);
});

test("a long recording: a side of which only a part comes is counted too, with what a person loses", () => {
  // Tenths of a second as macOS 26 gave them for 45 s (real-62, 60.2 min): no hole of a second in it, and nearly a third of the words gone.
  const part = "aa.aamsam.aamsam.aamsammsmm.ammsam.smmsmm.smm.amms" + "samsam.amm.ammsam.ammsammsam.smmsam.smmsmmamm.smm.";
  // And as the same minute sounded before and after it: the two sides are a little out of step, and nothing is missing.
  const whole = "aaa.aaa.maas.aaa.aaa.aaa.aasmaasaaa.aaa.aaa.aaasm.";
  const judged = (letters, lines) => oneSided(letters, { minutes: letters.length / 600, lines });
  const good = judged(whole.repeat(72), []);
  assert.equal(good.result, "passed", good.words);
  assert.doesNotMatch(good.words, /only a part/);

  const thin = whole.repeat(12) + part.repeat(4) + whole.repeat(12);
  const silent = judged(thin, []);
  assert.equal(silent.result, "FAILED");
  assert.match(silent.words, /; of the other side only a part came 1 times, at 1\.0 min: 9\.\d s of 2[67]\.\d s missing within 4[01]\.\d s/, "9.6 of 26.8 s within 40, by hand");
  assert.match(silent.words, /; the app NEVER TOLD 1 of the 1 holes of over 2 s: 1\.0 min \(4[01]\.\d s\)/);
  assert.equal(judged(thin).result, "FAILED", "also when nobody looks at the app's lines");
  const told = judged(thin, [[101, "the other side may have been missing for 40000 ms, some of it came"]]);
  assert.match(told.words, /told all of the 1 holes of over 2 s; it told 0 where nothing was missing/);
  assert.equal(told.result, "FAILED", "to tell it does not bring it back");
  assert.match(judged(thin.replace(/[ms]/g, (one) => ({ m: "s", s: "m" })[one])).words, /; of the microphone only a part came 1 times/);

  // Opened anew after four seconds: what is lost then is less than two seconds.
  const quick = judged(whole.repeat(12) + part.slice(0, 40) + whole.repeat(12), []);
  assert.equal(quick.result, "passed", quick.words);
  // A hole is counted once, as a hole.
  const hole = whole.repeat(12) + "mmm.mmm.mmm.mmm.mmm.mmm.mmm.mmm." + whole.repeat(12);
  assert.match(judged(hole, []).words, /the other side was missing 1 times, together 3\.3 s/, "with the last letter before it");
  assert.doesNotMatch(judged(hole, []).words, /only a part/);
});

test("the long recording's call can be one file of many minutes, each like the first one", () => {
  // A player that begins anew brings a broken tap back (real-60 to real-62): with a new one each minute the test never saw a long loss.
  const folder = mkdtempSync(join(tmpdir(), "el-call-"));
  try {
    const made = (...more) => {
      const file = join(folder, `${more.length}.wav`);
      execFileSync(process.execPath, [join(import.meta.dirname, "..", "soak-audio.mjs"), file, ...more]);
      return readFileSync(file);
    };
    const [one, three] = [made(), made("3")];
    assert.equal(one.length, 44 + 60 * 96_000);
    assert.equal(three.length, 44 + 3 * 60 * 96_000);
    assert.deepEqual([4, 40].map((at) => three.readUInt32LE(at)), [three.length - 8, three.length - 44], "its header knows its length");
    for (const minute of [0, 1, 2]) assert.ok(three.subarray(44 + minute * 60 * 96_000, 44 + (minute + 1) * 60 * 96_000).equals(one.subarray(44)));
  } finally {
    rmSync(folder, { recursive: true });
  }
});

test("the app that people have today has no call window, and is judged by its recording", () => {
  const seen = [{ at: 30_000, windows: [] }];
  const judged = (more) => call({ summary: { failures: [] }, seen, done: [], startedAt: 0, endedAt: 60_000 }, { words: "it went on", ...more });
  assert.equal(judged().words, "the call window never came");
  assert.deepEqual(judged({ window: false }), { result: "passed", words: "it went on; this app has no call window" });
});

test("quiet: nothing is cut while nobody speaks, and the first words are there at once", () => {
  const RATE = 16_000;
  // Quiet from 20 to 40 s, the stop at 25 s; and the same half a minute later.
  const rounds = [[20, 25, 40, 50], [50, 55, 70, 80]].map(([quiet, at, again, until]) => ({ quiet: quiet * RATE, at: at * RATE, stood: 400, again: again * RATE, until: until * RATE }));
  const judged = ({ mic = [[25.2, 0.4], [40.5, 0.2], [55.2, 0.4], [70.5, 0.2]], system = [[20.1, 20.7], [50.1, 20.7]], ...more } = {}) => afterQuiet({
    ...Object.fromEntries(Object.entries({ mic, system }).map(([name, without]) => {
      const side = Int16Array.from({ length: 80 * RATE }, (_, at) => 8_000 * Math.sin((2 * Math.PI * 440 * at) / RATE));
      for (const [second, long] of without) side.fill(0, Math.round(second * RATE), Math.round((second + long) * RATE));
      return [name, side];
    })), rounds, ...more
  });
  const good = judged();
  assert.equal(good.result, "passed", good.words);
  assert.match(good.words, /^400 ms while the other side said nothing: the microphone lost 400 ms until they spoke, and 200 ms after it; their words were in the recording 800 ms after the tone went on, with 0 ms missing later; /);
  assert.equal(judged({ mic: [[25.2, 0.4], [55.2, 0.4]], system: [[20.1, 20], [50.1, 20]] }).result, "passed", "a Mac on which nothing breaks");
  const wrong = {
    "a healthy recording is cut while nobody speaks": { mic: [[25.2, 0.4], [30, 0.2], [55.2, 0.4]] },
    "their words come too late": { system: [[20.1, 21.8], [50.1, 20.7]] },
    "they never come": { system: [[20.1, 29.9], [50.1, 20.7]] },
    "the end is silent": { system: [[20.1, 20.7], [50.1, 29.9]] },
    "something is missing later": { system: [[20.1, 20.7], [45, 0.1], [50.1, 20.7]] },
    "two openings": { mic: [[25.2, 0.4], [40.5, 0.25], [44, 0.25], [55.2, 0.4]] },
    "a wrong length": { failures: ["The recording says it is 199 s long; it recorded for 205 s."] }
  };
  for (const [why, how] of Object.entries(wrong)) assert.equal(judged(how).result, "FAILED", why);
  assert.equal(judged({ mic: [[40.5, 0.2]] }).result, "not measured", "the stops are in no file");
  assert.match(judged({ system: [[20.1, 10], [50.1, 20.7]] }).words, /^the other side was not quiet: /);
  assert.equal(judged({ rounds: [] }).result, "not measured");
  assert.equal(afterQuiet({ mic: new Int16Array(80 * RATE), system: new Int16Array(80 * RATE), rounds }).result, "not measured", "no tone");
});

test("the file with a person's answers: the only one, or the one macOS has open", () => {
  assert.equal(theOne(["/a/TCC.db"], []), "/a/TCC.db");
  assert.equal(theOne(["/a/TCC.db", "/b/TCC.db"], ["/x", "/b/TCC.db"]), "/b/TCC.db");
  assert.throws(() => theOne([], ["/x"]), /0 files/);
  assert.throws(() => theOne(["/a/TCC.db", "/b/TCC.db"], []), /2 files .* 0 of them/);
  // The rules run on GitHub's machines too: the place is handed in, so that nothing is written there either.
  for (const env of [{}, { GITHUB_ACTIONS: "true", RUNNER_ENVIRONMENT: "self-hosted" }]) assert.throws(() => allow("com.echoledger.taplook", "fade", env), /only written on a machine of GitHub's/);
});

test("full: how late the sound comes, and what the app says about its priority, stand beside the holes", () => {
  // A piece of 100 ms each 100 ms, looked at every 20 ms; the file was made 250 ms before the first look, and each piece is 50 ms old.
  const looks = (every, old) => Array.from({ length: 200 }, (_, i) => [1_000 + i * 20, 44 + Math.floor((i * 20) / every) * every * 32 + (250 - old) * 32]);
  assert.deepEqual(arrival(looks(100, 50), 750), { late: 90, latest: 130, wait: 100 });
  assert.deepEqual(arrival(looks(1_000, 50), 750), { late: 550, latest: 1_030, wait: 1_000 }, "a second at a time is heard");
  assert.equal(arrival([], 750), null);
  assert.equal(arrival(looks(100, 50), 0), null, "nobody knows when the file was made");
  const whole = { heard: true, seconds: 48, holes: 0, longestMs: 0, lostMs: 0, cuts: 0 };
  const side = { free: whole, full: whole };
  const said = full({ mic: side, system: side, reference: side, load: 1, late: { free: { late: 90, latest: 130, wait: 100 }, full: null }, log: ["Mic: no"], ranks: { app: "below normal", load: "normal", threads: "6: 30, 26: 2" }, wanted: "below normal" });
  assert.equal(said.result, "passed");
  assert.match(said.words, /in the file after: free 90 ms \(at most 130\), the longest wait for more 100 ms; full not measured\. The app's log about priority and room: Mic: no\. Its threads by priority: 6: 30, 26: 2$/);
});

test("alone: what happens with no app of ours is the machine's own doing, and no pass", () => {
  assert.match(alone({ text: text(), times, lostFront: [] }).words, /^100 numbers typed in 10 s with no app of ours running: every one arrived/);
  assert.equal(alone({ text: text(), times }).result, "passed");
  const other = alone({ text: text(), times, lostFront: [{ at: 3_700, to: "WindowsTerminal" }] });
  assert.equal(other.result, "not measured");
  assert.match(other.words, /WindowsTerminal came to the front, the first time 3700 ms after the typing began: that is this machine's own doing$/);
  assert.match(alone({ text: text([FIRST + 7, FIRST + 8]), times }).words, /2 of 100 numbers got lost, the first 700 ms after/);
  for (const nothing of [{ text: "", times: [] }, { text: "\n", times }]) assert.equal(alone(nothing).result, "not measured");
});

test("typing: a file with not one number in it says nothing about the window", () => {
  const nothing = typing(good, { text: "\n", times });
  assert.equal(nothing.result, "not measured");
  assert.match(nothing.words, /^not one of 100 numbers/);
  assert.equal(typing(good, { text: "10000", times }).result, "FAILED", "one that arrived shows that the way there was open");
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

test("typing: what the test itself took by its press in our window is told, and only that", () => {
  // Number 50 was done at 5000, and the one before it at 4900.
  const press = (from, to) => ({ code: 0, lines: [...lines.slice(0, 2), { at: 5_100, text: `smoke test:   a press in the window had the keyboard from ${from} to ${to}` }, lines[2]] });
  const lost = (n, from, to) => typing(press(from, to), { text: text([FIRST + n]), times });
  assert.equal(lost(50, 4_950, 5_040).result, "passed");
  assert.match(lost(50, 4_950, 5_040).words, /every one arrived, but 1 in the moment the test itself pressed into our window$/);
  assert.equal(lost(52, 4_950, 5_040).result, "FAILED", "a moment later");
  assert.equal(lost(48, 4_950, 5_040).result, "FAILED", "a moment before");
  assert.equal(lost(50, 3_000, 5_040).result, "FAILED", "no press takes two seconds");
  assert.equal(typing(good, { text: text([FIRST + 50]), times }).result, "FAILED", "an older build does not say it");
});

test("typing: a lost number is a failure wherever it went, and it is said whether our window had the keyboard", () => {
  const saw = (spans) => typing({ code: 0, lines: [...lines, { at: 9_500, text: `smoke test:   the call window had the keyboard at ${spans}` }] }, { text: text([FIRST + 50]), times });
  assert.equal(saw("[[4950,5010]]").result, "FAILED");
  assert.match(saw("[[4950,5010]]").words, /our window had the keyboard at 1 of them/);
  assert.equal(saw("[]").result, "FAILED");
  assert.match(saw("[[1000,1200]]").words, /our window had the keyboard at 0 of them/);
  assert.doesNotMatch(typing(good, { text: text([FIRST + 50]), times }).words, /our window/, "an older build does not say it");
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
  const jumps = [{ at: 2000, hours: 1 }, { at: 8000, hours: 1 }];
  assert.equal(clock(good, jumps, { run: withLines(), jumps }).result, "passed");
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

/** Fifty calls, 5 s apart: 49 of 20 s and the last of 3 minutes. The window comes 3 s after each start, and the app's windows are listed every second. */
const fifty = Array.from({ length: 50 }, (_, i) => ({ startedAt: i * 25_000, endedAt: i * 25_000 + (i < 49 ? 20_000 : 180_000) }));
/** `stands(n, into)`: does the window stand in call n, so many seconds after its start? */
const listed = (stands, twice = []) => Array.from({ length: 49 * 25 + 185 }, (_, second) => {
  const n = Math.min(49, Math.floor(second / 25)) + 1;
  return { at: second * 1000, windows: stands(n, second - (n - 1) * 25) ? Array(twice.includes(n) ? 2 : 1).fill(big) : [{ ...big, onTop: false }] };
});
const over = (n) => (n < 50 ? 20 : 180);
const watched = (without = [], twice = []) => listed((n, into) => into >= 3 && into <= over(n) && !without.includes(n), twice);
const summary50 = { calls: 50, failures: [] };

test("many calls: the window comes in each of them, never two at once, and goes again", () => {
  const good = manyCalls({ summary: summary50, calls: fifty, seen: watched() }, 50);
  assert.equal(good.result, "passed", good.words);
  assert.match(good.words, /^50 calls in one run of the app: .* in every one .*, never two at once; .* after 49 of 49/);
  assert.match(manyCalls({ summary: summary50, calls: fifty, seen: watched([7, 31]) }, 50).words, /never came in 2 of 50 calls: 7, 31$/);
  assert.match(manyCalls({ summary: summary50, calls: fifty, seen: watched([], [12]) }, 50).words, /two call windows at once in call 12$/);
});

test("many calls: a window that is hardly there, comes late or goes early is a failure", () => {
  const say = (stands) => manyCalls({ summary: summary50, calls: fifty, seen: listed(stands) }, 50);
  assert.match(say((n, into) => into >= 3 && into <= over(n)).words, /every one of them within 3 s \(10 are allowed\) and stood until its end/);
  assert.match(say((n, into) => into === 3).words, /^the call window went away before the end of 50 of 50 calls: 1 \(after 4 s\), 2 /);
  assert.match(say((n, into) => into >= 3 && into <= (n === 50 ? 8 : 20)).words, /^the call window went away before the end of 1 of 50 calls: 50 \(after 9 s\)$/);
  assert.match(say((n, into) => into >= (n >= 30 ? 18 : 3) && into <= over(n)).words, /^the call window came later than 10 s in 21 of 50 calls: 30 \(18 s\), 31 /);
  assert.match(say((n, into) => into >= 3 && into <= over(n) && !(n === 12 && into === 9)).words, /^the call window went away before the end of 1 of 50 calls: 12 \(after 9 s\)$/, "it blinks once");
  assert.equal(say((n, into) => into >= 10 && into <= over(n) - 4).result, "passed", "the last moment it may come, and the first it may go");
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

/** Four minutes with a voice that speaks for 2 s and pauses for 1, and from second 70 to 130 what `held` says. */
const minuteOf = (held, level = 3_000) => Int16Array.from({ length: 240 * 16_000 }, (_, at) => {
  const second = at / 16_000;
  const speaks = second >= 70 && second < 130 ? held(second) : true;
  return speaks && second % 3 < 2 ? level * Math.sin(at / 6) : 0;
});

test("held: it says whether the sound of that minute is in the file, and what the app said of it", () => {
  const says = (mic, system, log = []) => heldSound({ mic, system }, { from: 70 * 16_000, seconds: 60 }, log);
  const [whole, lost, half] = [minuteOf(() => true), minuteOf(() => false), minuteOf((second) => second < 100)];
  assert.equal(says(lost, lost), "of the 57 s in the middle of it the file has 0 s of the microphone's sound and 0 s of the computer's (as long before: 38 s and 38 s): that minute is lost, silence stands in its place, and the app's log says nothing of it");
  assert.match(says(whole, whole), /has 38 s of the microphone's sound and 38 s of the computer's \(as long before: 38 s and 38 s\): it is all there$/);
  assert.match(says(half, half), /: a part of it is lost, silence stands in its place, and/);
  assert.match(says(whole, lost), /: a part of it is lost/, "one side alone is not the whole minute");
  assert.match(says(lost, lost, ["the recording stood still for 60 s"]), /, and the app's log says: the recording stood still for 60 s$/);
  // The app had written the last moment before, and what waited in the device's own buffer comes behind it.
  assert.match(says(minuteOf((second) => second < 71), minuteOf((second) => second > 129)), /has 0 s of .* and 0 s of .*: that minute is lost/);
  const quiet = minuteOf(() => true, 20);
  assert.match(says(quiet, whole), /^whether the sound of that minute is in the file was not measured: before it the microphone's side has only 0 s/);
});

test("openings: one that does not come back is a failure with its step, and too few are no answer", () => {
  const good = (number, block = 180) => ({ try: number, ms: [{ tap: 5, device: 20, sound: 21, start: 90, ...(block && { block }) }] });
  const some = [1, 2, 3, 4].map((number) => good(number, 100 + number * 10));
  assert.deepEqual(openings([...some, { over: 4 }], 4), { result: "passed", words: "4 openings, each came back; the first sound usually came after 130 ms, at the latest after 140" });
  const stuck = [...some.slice(0, 2), { try: 3, hangs: ["start"] }];
  assert.match(openings([...stuck, { try: 3, back: false, after: 180_000 }], 4).words, /^1 of 3 openings did not come back in 10 s \(it stood in: start\), and never did in three minutes; /);
  assert.match(openings([...stuck, { try: 3, back: true, after: 14_230 }, good(4), { over: 4 }], 4).words, /^1 of 4 openings .*, 1 of them did after 14.2 s; /);
  assert.equal(openings([...stuck, { try: 3, back: true, after: 14_230 }, good(4), { over: 4 }], 4).result, "FAILED", "also when it came back");
  assert.equal(openings([{ try: 0, hangs: ["start"] }], 4).result, "FAILED", "the first one of two");
  for (const [why, lines] of Object.entries({ "too few": some, "no end": [...some, good(5)], "an error": [...some.slice(0, 2), { error: "start: 560227702" }], "one brought nothing": [...some.slice(0, 3), good(4, null), { over: 4 }], nothing: [] })) {
    assert.equal(openings(lines, 4).result, "not measured", why);
  }
});

test("call: a recording that never began is a failure, and what could not be done to it is said once", () => {
  const never = { ...recorded, summary: { ...recorded.summary, failures: ["No recording started. The app said: so"] } };
  const needs = Array(180).fill("both files were compared");
  assert.deepEqual(call(never, { words: "so", needs }), { result: "FAILED", words: "No recording started. The app said: so" });
  assert.equal(call({ ...recorded, done: [] }, { words: "so", needs }).words, "it was not done: both files were compared");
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

test("the computer's sound through a tap: whole, chopped as on macOS 26, silent, or nothing to hear", () => {
  const look = (silent, micSilent = 0, frames = 12_000) => ({ frames, silent, micSilent });
  assert.equal(throughTap([look(40), look(0)]), "whole", "a tone has a zero now and then");
  assert.equal(throughTap([look(10_850), look(10_850)]), "chopped", "49 of 512 frames had sound");
  assert.equal(throughTap([look(12_000), look(12_000)]), "silent");
  assert.equal(throughTap([look(12_000, 12_000)]), "no tone", "the player had stopped: that is no fault of the tap");
  assert.equal(throughTap([look(12_000, 12_000)], false), "silent", "a Mac whose microphone cannot hear the tone");
  assert.equal(throughTap([look(0, 0, 0)]), "no blocks");
  assert.equal(throughTap([]), "no blocks");
});

test("half an hour of listening: what of a tone and of the microphone never came, each side for itself", () => {
  // A quarter of a second each, at 48 kHz.
  const look = (silent = 0, micSilent = 0, over = {}) => ({ frames: 12_000, silent, micSilent, longest: 12, rate: 48_000, ...over });
  const looks = (...odd) => { const all = Array.from({ length: 240 }, () => look(40)); for (const [at, one] of odd) all[at] = one; return all.map((one, i) => ({ at: (i + 1) * 250, ...one })); };
  const minute = (...odd) => listened(looks(...odd), { minutes: 1 });
  assert.equal(minute().result, "passed", "a tone has a zero now and then");
  assert.match(minute().words, /the computer's sound was never missing.*the microphone was never missing/);
  // Three seconds in pieces: no single one is long, and together they are one stretch.
  const pieces = minute(...[40, 42, 44, 46, 48, 50, 52, 54, 56, 58, 60, 62].map((at) => [at, look(9_600)]));
  assert.equal(pieces.result, "FAILED");
  assert.match(pieces.words, /the computer's sound was missing 1 times, together 2\.4 s, the longest 2\.4 s, at 0\.2 min: 2\.4 of 5\.8 s/);
  const short = minute([40, look(9_600)], [200, look(0, 4_800)]);
  assert.equal(short.result, "passed", "shorter than the app may need, and still told");
  assert.match(short.words, /the computer's sound was missing 1 times.*the microphone was missing 1 times/);
  // No block at all came for four seconds: that is missing on both sides, and a program that stands still says so once, late.
  assert.equal(minute([80, look(0, 0, { longest: 4_000 })]).result, "FAILED");
  assert.match(minute([80, look(0, 0, { longest: 4_000 })]).words, /computer's sound was missing 1 times.*microphone was missing 1 times/);
  assert.equal(listened(looks().slice(0, 100), { minutes: 1 }).result, "not measured", "it ended early");
  assert.equal(listened(looks().map((one) => ({ ...one, silent: 12_000 })), { minutes: 1 }).result, "not measured", "a tone that never came says nothing");
  const deaf = listened(looks().map((one) => ({ ...one, micSilent: 12_000 })), { minutes: 1 });
  assert.equal(deaf.result, "passed");
  assert.match(deaf.words, /the microphone gave no sound at all: not measured/);
  // No block comes any more: nothing is counted then, and that is missing as well.
  const gone = listened(looks().map((one, i) => (i < 200 ? one : { ...one, frames: 0, silent: 0, longest: 0 })), { minutes: 1 });
  assert.equal(gone.result, "FAILED");
  assert.match(gone.words, /computer's sound was missing 1 times, together 10\.0 s.*microphone was missing 1 times, together 10\.0 s/);
  // It was whole at first, and then it went for good: that is the tap's fault.
  assert.equal(listened(looks().map((one, i) => (i < 20 ? one : { ...one, silent: 12_000 })), { minutes: 1 }).result, "FAILED");
});

test("killed: the lines are back at once, late, or never", () => {
  const at = 10_500;
  const after = (ms, lines) => stands((t, one) => (t < at ? {} : t < at + ms ? { page: null } : { pages: 2, page: { lines: lines ?? one.page.lines } }));
  assert.equal(killed(after(1_000), at).result, "passed");
  assert.match(killed(after(6_000), at).words, /only after 6500 ms/);
  assert.match(killed(after(1_000, 3), at).words, /never came back/);
});

test("killed: with thousands of lines before it the new page has to be told of all of them, and to miss none", () => {
  const at = 10_500;
  const after = (more) => stands((t, one) => ({ pages: t < at + 1_000 ? 1 : 2, page: t > at && t < at + 1_000 ? null : { lines: 120, told: 3_000 + Math.floor(t / 2_000), missing: [], ...(t > at ? more : {}) } }));
  const whole = killed(after(), at, "", { all: true });
  assert.equal(whole.result, "passed", whole.words);
  assert.match(whole.words, /120 lines stood in it \d+ ms later, and it was told of all 300\d lines$/);
  assert.match(killed(after({ told: 200 }), at, "", { all: true }).words, /^the new page was never told of all 300\d lines: 200 at the end$/);
  assert.match(killed(after({ missing: [2_000] }), at, "", { all: true }).words, /never told of all .* 1 of them not drawn/);
});

test("killed: a page that is still the same one proves nothing", () => {
  assert.equal(killed(stands(), 10_500).result, "not measured");
  assert.equal(killed(stands(() => ({ page: { lines: 0 } })), 10_500).result, "not measured");
});

test("killed: a process that was found too late or not at all is not measured, and it is said which one it was", () => {
  // 27 December 2026, Windows 11 on Arm: the search took 18 s, and the window had stood its 20 s.
  const late = killed(stands(), 10_000_000, "page's process 12");
  assert.equal(late.result, "not measured");
  assert.match(late.words, /only after the window had stood its time.*page's process 12/);
  const none = killed(stands(), 0, "no page's process among 1 of the app");
  assert.equal(none.result, "not measured");
  assert.match(none.words, /no process was ended.*among 1 of the app/);
  assert.match(killed(stands(), 10_500, "page's process 12").words, /still the same page.*page's process 12/);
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

test("narrow: all of it in the window, or what was not", () => {
  const page = { lines: 5, wide: 430, high: 310, beyond: false, cut: 0, newest: true };
  const small = { place: [80, 60], size: [860, 620], display: [0, 0, 1024, 768], scale: 1, page };
  const look = (change = () => ({})) => narrow(stands((t) => ({ ...small, ...change(t) })), { letters: 200, picture: "narrow.png" });
  assert.equal(look().result, "passed");
  assert.match(look().words, /1024 wide.*all 17 times; to look at: narrow\.png$/);
  // The first 3 s are the page's own, and a screen with more dots counts the same.
  assert.equal(look((t) => (t < 5_000 ? { page: { ...page, cut: 2 } } : {})).result, "passed");
  assert.equal(look(() => ({ place: [160, 120], size: [1720, 1240], display: [0, 0, 2048, 1536], scale: 2 })).result, "passed");
  for (const [wrong, words] of [[{ cut: 1 }, /a line was cut off/], [{ beyond: true }, /moved sideways/], [{ newest: false }, /newest line was not/]]) {
    const run = look((t) => (t > 19_000 ? { page: { ...page, ...wrong } } : {}));
    assert.equal(run.result, "FAILED");
    assert.match(run.words, words);
    assert.match(run.words, /2 of 17 times/);
  }
  assert.match(look(() => ({ place: [200, 60] })).words, /partly outside the screen/);
});

/** What the app asks its page (PAGE in stands.rs), of a page 512 × 310 with these lists of lines: `[left, top, right, bottom]` each. */
function pageSays(lists, window, ids = []) {
  const asks = readFileSync(new URL("../../src-tauri/src/smoke/stands.rs", import.meta.url), "utf8").match(/const PAGE: &str = r#"(.*?)"#;/s)[1];
  const at = ([left, top, right, bottom]) => ({ left, top, right, bottom, width: right - left, height: bottom - top });
  const lines = lists.flatMap(({ box, lines }) => {
    const list = box && { getBoundingClientRect: () => at(box) };
    return lines.map((line, i) => ({ __reactFiber$1: { key: null, return: { key: ids[i] ?? null, return: null } }, getBoundingClientRect: () => at(line), closest: (what) => (what === ".mdb-box" ? list : null) }));
  });
  const page = { querySelectorAll: (what) => (what === ".mdw-line" ? lines : []), documentElement: { scrollWidth: 512 } };
  const { cut, newest, told, missing, twice, times } = JSON.parse(new Function("document", "window", "innerWidth", "innerHeight", "devicePixelRatio", `return ${asks}`)(page, window ?? {}, 512, 310, 2));
  return window ? { told, missing, twice, times } : { cut, newest };
}

test("the page counts a line as there only where its own list shows it", () => {
  const me = { box: [0, 40, 180, 170], lines: [[10, 60, 170, 90], [10, 120, 170, 160]] };
  const them = { box: [180, 40, 512, 170], lines: [[190, 20, 500, 60], [190, 100, 500, 168]] };
  assert.deepEqual(pageSays([me, them]), { cut: 0, newest: true });
  // Inside the window, and behind the strip and the bottom bar.
  assert.deepEqual(pageSays([me, { ...them, lines: [[190, 180, 500, 220]] }]), { cut: 0, newest: false });
  assert.deepEqual(pageSays([{ ...me, lines: [[10, 150, 170, 190]] }, them]), { cut: 0, newest: false }, "the other side's newest line does not speak for this one");
  assert.deepEqual(pageSays([me, { ...them, lines: [[190, 0, 500, 38]] }]), { cut: 0, newest: false }, "scrolled away at the top");
  // Inside the window, and under what stands beside the list.
  assert.deepEqual(pageSays([{ ...me, lines: [[10, 120, 200, 160]] }, them]), { cut: 1, newest: true });
  // A list that reaches out of the window shows only what is in the window.
  assert.deepEqual(pageSays([{ box: [180, 40, 560, 340], lines: [[190, 280, 540, 330]] }]), { cut: 1, newest: false });
  assert.deepEqual(pageSays([{ box: null, lines: [[10, 60, 170, 90]] }]), { cut: 1, newest: false });
  assert.deepEqual(pageSays([]), { cut: 0, newest: false });
});

test("narrow: ordinary letters, a wide screen, no line and an older build prove nothing", () => {
  const page = { lines: 5, wide: 430, high: 310, beyond: false, cut: 0, newest: true };
  const small = { place: [80, 60], size: [860, 620], display: [0, 0, 1024, 768], scale: 1, page };
  const asked = { letters: 200, picture: null };
  for (const change of [{ page: { ...page, wide: 860 } }, { display: [0, 0, 1920, 1080] }, { page: { ...page, lines: 0 } }, { page: null }]) {
    assert.equal(narrow(stands(() => ({ ...small, ...change })), asked).result, "not measured", JSON.stringify(change));
  }
  const older = narrow(stands(() => ({ ...small, page: { lines: 5, wide: 430, beyond: false } })), asked);
  assert.equal(older.result, "FAILED", "a page that does not say it is no pass");
  assert.equal(narrow(good, asked).result, "not measured");
});

test("narrow: a line that just came has until the next look, and one that stays behind does not", () => {
  const page = { lines: 5, wide: 430, high: 310, beyond: false, cut: 0, newest: true };
  const look = (page_) => narrow(stands((t) => ({ place: [80, 60], size: [860, 620], display: [0, 0, 1024, 768], scale: 1, page: { ...page, ...page_((t - 2_000) / 1_000) } })), { letters: 200, picture: null });
  const grows = (second) => 1 + Math.floor(second / 2);
  // A new line every other second, and in the look at that moment the list is still on its way to it.
  assert.equal(look((second) => ({ lines: grows(second), newest: second % 2 === 1 })).result, "passed");
  assert.match(look((second) => ({ lines: grows(second), newest: second < 10 })).words, /newest line was not in the window \(10 of 17 times\)|newest line was not in the window \(9 of 17 times\)/);
  assert.equal(look((second) => ({ lines: grows(second), newest: second !== 11 })).result, "FAILED", "no line came in that second");
  assert.equal(look((second) => ({ lines: second + 1, newest: second < 10 })).result, "FAILED", "one line after the other, and none of them is ever there");
});

test("narrow: the window's own words have to be in the language that was asked for", () => {
  const page = { lines: 5, wide: 430, high: 310, beyond: false, cut: 0, newest: true };
  const look = (lang, more) => narrow(stands(() => ({ place: [80, 60], size: [860, 620], display: [0, 0, 1024, 768], scale: 1, page: { ...page, ...more } })), { letters: 200, picture: null, lang }).result;
  assert.equal(look("ur", { lang: "ur" }), "passed");
  assert.equal(look("ur", { lang: "en" }), "not measured");
  assert.equal(look("ur", {}), "not measured", "an older build knows no --urdu and shows English");
  assert.equal(look("en", {}), "passed");
});

test("changes: each step has to say that it was good, and an older build proves nothing", () => {
  const steps = [
    "ok: another person in the call: nothing of the first one after 80 ms, nor for 22 s of late news of them",
    "ok: a second call during the first: this one goes on, and nothing of the other stands in it",
    "ok: page process ended with 34 lines: every line was back once after 900 ms, and the second person's deal and sentence with them"
  ].map((text, i) => ({ at: 2_000 + i, text: `[echoledger] smoke test: ${text}` }));
  const run = (some) => ({ code: 0, lines: [...lines.slice(0, 2), ...some, lines[2]] });
  assert.equal(changes(run(steps)).result, "passed");
  assert.match(changes(run(steps)).words, /34 lines: every line was back once after 900 ms/);
  for (const i of [0, 1, 2]) assert.equal(changes(run(steps.toSpliced(i, 1))).result, "not measured", steps[i].text);
  assert.equal(changes(good).result, "not measured");
  const left = "[echoledger] smoke test: call window failed: the call is with another person for 2000 ms, and the first one is in the window";
  assert.match(changes({ code: 12, lines: [...lines.slice(0, 2), { at: 3_000, text: left }] }).words, /the first one is in the window$/);
});

test("ownPart: what the machine stood still at the same time is not the page's own, and is taken away once", () => {
  assert.equal(ownPart([1_000, 200], []), 200);
  assert.equal(ownPart([1_000, 200], [[5_000, 300]]), 200, "at another time");
  assert.equal(ownPart([1_000, 200], [[1_000, 200]]), 0);
  assert.equal(ownPart([1_000, 200], [[1_100, 40]]), 160, "only what it really stood still, and nothing around it");
  assert.equal(ownPart([1_000, 200], [[1_100, 40], [1_100, 40], [1_120, 30]]), 150);
  assert.equal(ownPart([1_000, 135], [[1_050, 26]]), 109, "a hiccup of the machine does not hide a freeze");
  assert.equal(ownPart([1_000, 90], [[975, 85]]), 30, "only what lies in it");
  assert.equal(ownPart([1_000, 90], [[975, 85]], 30), 5, "the places of the two clocks may be 30 ms apart");
});

/** Twelve minutes with an open window: a report every second, a line every two. `change` may alter one of them. */
function longRun(change = () => ({})) {
  const seen = Array.from({ length: 720 }, (_, second) => {
    const one = { shows: "window", pages: 1, visible: true, second, said: Math.floor(second / 2) + 1, page: { lines: 20, newest: true, told: Math.floor(second / 2) + 1, missing: [], twice: 0 }, late: second ? [] : null, machine: [] };
    return { at: 2_000 + second * 1_000, text: `[echoledger] smoke test: stands ${JSON.stringify({ ...one, ...change(second) })}` };
  });
  return { code: 0, lines: [...seen, { at: 730_000, text: "[echoledger] smoke test: ok" }] };
}
const flat = (more = () => ({})) => Array.from({ length: 11 }, (_, i) => ({ minute: i + 1, app: 150 + i, page: 200 + i, ...more(i + 1) }));
const judged = (change, memory = flat()) => long(longRun(change), memory, { minutes: 12 });

test("long: flat, calm and whole", () => {
  const { result, words } = judged();
  assert.equal(result, "passed", words);
  assert.match(words, /^12 minutes, watched for 719 s, 360 lines; app 153\.0 MB in minute 4, 160\.0 MB in minute 11; page 203\.0 MB in minute 4, 210\.0 MB in minute 11; 0 freezes/);
});

test("long: a freeze of the page's own is a failure with its place, one of the whole machine is only told", () => {
  const one = judged((second) => (second === 300 ? { late: [[299_500, 81]] } : {}));
  assert.equal(one.result, "FAILED");
  assert.match(one.words, /^1 freezes over 50 ms: 81 ms at 4:59/);
  const hiccup = judged((second) => (second % 60 === 59 ? { late: [[second * 1_000 - 500, 135]], machine: [[second * 1_000 - 450, 26]] } : {}));
  assert.equal(hiccup.result, "FAILED");
  assert.match(hiccup.words, /^12 freezes over 50 ms: 109 ms at 0:58/);
  const beside = judged((second) => (second === 300 ? { late: [[299_500, 75], [299_700, 66]], machine: [[299_474, 26]] } : {}));
  assert.equal(beside.result, "passed", "the timer's own wait and the two clocks may be all of it");
  assert.match(beside.words, /0 freezes of the page's own over 50 ms, 2 that may have been over it \(at most 75 ms\)$/);
  assert.equal(judged((second) => (second === 300 ? { late: [[299_500, 67]] } : {})).result, "FAILED");
  const both = judged((second) => (second === 300 ? { late: [[299_500, 81]], machine: [[299_490, 90]] } : {}));
  assert.equal(both.result, "passed");
  assert.match(both.words, /0 freezes of the page's own over 50 ms, 1 more while the machine itself stood still$/);
});

test("long: what grows, goes away, loads again or falls behind is a failure", () => {
  assert.match(judged(undefined, flat((minute) => ({ page: 200 + minute * 14 }))).words, /^the page grew by 98\.0 MB from minute 4 to 11, 96 are allowed/);
  assert.match(judged(undefined, flat((minute) => ({ app: 150 + minute * 7 }))).words, /^the app grew by 49\.0 MB/);
  assert.match(judged((second) => (second === 400 ? { visible: false } : {})).words, /^the window was gone 1 of 720 times/);
  assert.match(judged((second) => (second > 400 ? { pages: 2 } : {})).words, /^its page was loaded 1 times more/);
  const page = (second, more) => ({ page: { lines: 20, newest: true, told: Math.floor(second / 2) + 1, missing: [], twice: 0, ...more } });
  assert.match(judged((second) => (second === 401 ? page(second, { newest: false }) : {})).words, /^the newest line was not in the window 1 of 717 times/, "no line came since the look before");
  assert.match(judged((second) => (second === 400 || second === 401 ? page(second, { newest: false }) : {})).words, /^the newest line was not in the window 2 of 717 times/, "it came, and a second later it is not there either");
  // A list draws its newest 60 lines and no more, so how many are drawn does not say that one came.
  const onItsWay = judged((second) => (second >= 300 && second % 2 === 0 ? page(second, { lines: 120, newest: false }) : page(second, { lines: 120 })));
  assert.equal(onItsWay.result, "passed");
  assert.match(onItsWay.words, /; 210 times the line that had just come was not wholly there yet, and at the next look it was$/, "it is said");
  assert.match(judged((second) => page(second, { lines: 1, missing: second > 3 ? [2_000, 4_000] : [] })).words, /^a line that was said was not on the screen 715 of 720 times/, "one line drawn of 360");
  assert.match(judged((second) => page(second, { told: Math.min(100, Math.floor(second / 2) + 1) })).words, /^a line that was said was not on the screen/);
  assert.match(judged((second) => (second === 400 ? page(second, { twice: 1 }) : {})).words, /^a line was drawn twice 1 times/);
  assert.equal(judged((second) => (second === 400 ? { page: null } : {})).result, "passed", "a look without an answer is no missing line");
});

/** Forty minutes nobody looked into, the page's process ended at minute 30, and two pictures every ten minutes. */
const leftAlone = (change = () => ({}), { at = 30 * 60_000 + 2_000, pictures = [10, 20, 30].map((minute) => ({ minute, same: false })), after = { same: false }, more = [] } = {}) => unwatched({ code: 0, lines: [...lines.slice(0, 2), ...Array.from({ length: 2_400 }, (_, second) => {
  const t = 2_000 + second * 1_000;
  return { at: t, text: `[echoledger] smoke test: stands ${JSON.stringify({ shows: "window", drawn: true, visible: true, pages: t > at + 1_200 ? 2 : 1, second, said: Math.floor(second / 2) + 1, machine: [], ...change(t, at) })}` };
}), ...more, { at: 2_403_000, text: "[echoledger] smoke test: ok" }] }, Array.from({ length: 40 }, (_, n) => ({ minute: n + 1, app: 150 + n / 10, page: 200 })), { minutes: 40, at, who: "page's process 12", pictures, after });

test("unwatched: a page that nobody asks stands, draws, and comes back when its process ends", () => {
  const { result, words } = leftAlone();
  assert.equal(result, "passed", words);
  assert.match(words, /^30 minutes in which nobody looked into the page, 900 lines; .*in all 3 pairs of pictures it had drawn; its process was ended with \d+ lines said: a new page had drawn \d+ ms later, and it draws$/);
});

test("unwatched: what the app itself saw go wrong, a still picture and a page that stays away are failures", () => {
  const again = { at: 600_000, text: "[echoledger] the call window's page stopped answering: loaded again, the recording goes on" };
  assert.match(leftAlone(undefined, { more: [again] }).words, /^the app loaded the page again 1 times, the first time in minute 9/);
  assert.match(leftAlone((t) => (t === 602_000 ? { shows: "bar" } : {})).words, /^the window was gone 1 of 1800 times/);
  assert.match(leftAlone(undefined, { pictures: [{ minute: 10, same: false }, { minute: 20, same: true }] }).words, /^the window showed the same picture for some seconds in minute 20/);
  assert.match(leftAlone((t, at) => (t > at ? { pages: 1, drawn: false } : {})).words, /^the page never came back after its process was ended/);
  assert.match(leftAlone((t, at) => (t > at && t < at + 8_000 ? { pages: 1, drawn: false } : {})).words, /^the page came back only after \d+ ms/);
  assert.match(leftAlone((t, at) => (t > at ? { pages: 1, drawn: false, shows: t > at + 60_000 ? "bar" : "window" } : {})).words, /^the page never came back .* only the small bar was left/);
  assert.match(leftAlone(undefined, { after: { same: true } }).words, /^the new page showed the same picture/);
});

test("unwatched: no picture, no ended process and too little time are no pass", () => {
  assert.equal(leftAlone(undefined, { pictures: [] }).result, "not measured");
  assert.equal(leftAlone(undefined, { pictures: [{ minute: 10, same: null }] }).result, "not measured");
  assert.equal(leftAlone(undefined, { at: 0 }).result, "not measured");
  assert.equal(leftAlone(undefined, { after: null }).result, "not measured");
  assert.equal(leftAlone(() => ({ said: 5 })).result, "not measured");
});

test("upTo and worse: a long stand is judged up to the moment its page was ended, and the worse half counts", () => {
  const run = longRun();
  const half = upTo(run, 362_500);
  assert.equal(standing(half.lines).length, 361);
  assert.equal(half.lines.at(-1).text, run.lines.at(-1).text, "how it ended stays");
  assert.equal(long(half, flat().filter(({ minute }) => minute <= 6), { minutes: 6 }).result, "passed");
  const [good, open, bad] = [["passed", "a"], ["not measured", "b"], ["FAILED", "c"]].map(([result, words]) => ({ result, words }));
  assert.deepEqual(worse(good, open), { result: "not measured", words: "a · b" });
  assert.deepEqual(worse(open, bad), { result: "FAILED", words: "b · c" });
  assert.deepEqual(worse(good, good), { result: "passed", words: "a · a" });
});

test("long: too little time, too few lines, a page nobody watched and no memory are no pass", () => {
  for (const [what, change, memory] of [
    ["a build that does not watch", () => ({ late: undefined })],
    ["a page that did not answer in the last ten seconds", (second) => (second >= 710 ? { late: null } : {})],
    ["a page that was watched only after ten seconds", (second) => (second < 10 ? { late: null } : {})],
    ["a page that hardly answers", (second) => (second % 8 ? {} : { page: null })],
    ["a build that does not say which lines are drawn", () => ({ page: { lines: 20, newest: true } })],
    ["lines that stopped", (second) => ({ said: Math.min(100, second) })],
    ["no memory", undefined, []],
    ["memory of a program that was not found", undefined, flat(() => ({ page: 0 }))]
  ]) assert.equal(judged(change, memory).result, "not measured", what);
  assert.equal(long(longRun(), flat(), { minutes: 180 }).result, "not measured", "it ended after twelve minutes");
  assert.equal(long(good, flat(), { minutes: 12 }).result, "not measured");
});

test("long: an answer that did not come is no hole when the next one has it all, and what stood still in between counts", () => {
  const silent = (second) => second > 400 && second < 460;
  assert.equal(judged((second) => (silent(second) ? { late: null } : {})).result, "passed");
  const froze = judged((second) => (silent(second) ? { late: null, page: null } : second === 460 ? { late: [[401_000, 58_000]] } : {}));
  assert.equal(froze.result, "FAILED");
  assert.match(froze.words, /1 freezes over 50 ms: 58000 ms at 6:41/);
});

const placesOf = (count) => Array.from({ length: count }, (_, n) => [n * 2_000, n * 2_000 + 1_200]);
/** A page with `count` lines, all of them drawn. */
const drew = (count, more) => ({ lines: count, newest: true, told: count, missing: [], twice: 0, times: placesOf(count).slice(-20), at: count * 2_000 + 6_000, ...more });
/** Thirty seconds with lines: one every two seconds, a look every second. The window opened six seconds into the call. */
const withLines = (change = () => ({})) => ({ code: 0, lines: [...lines.slice(0, 2), ...Array.from({ length: 30 }, (_, second) => {
  const count = Math.floor(second / 2) + 1;
  return { at: 2_000 + second * 1_000, text: `[echoledger] smoke test: stands ${JSON.stringify({ shows: "window", visible: true, pages: 1, second, said: count, page: drew(count), ...change(second, count) })}` };
}), { at: 33_000, text: "[echoledger] smoke test: ok" }] });

test("linesHeld: every line said is drawn once, and a busy computer may be late but not lose one", () => {
  assert.match(linesHeld(withLines()).words, /^15 lines said and each on the screen once$/);
  const onItsWay = withLines((second, count) => (second % 2 ? {} : { page: drew(count, { missing: [(count - 1) * 2_000], newest: count === 1 }) }));
  assert.equal(linesHeld(withLines((second, count) => (second % 2 ? {} : { page: drew(count, { missing: [(count - 1) * 2_000] }) }))).result, "passed", "a line that just came has until the next look");
  assert.equal(linesHeld(onItsWay, { mayBeLate: true }).result, "passed");
  const late = withLines((second, count) => ([12, 13].includes(second) ? { page: drew(count, { missing: [12_000] }) } : {}));
  assert.match(linesHeld(late).words, /^a line that was said was not on the screen \(1 times\)/);
  assert.match(linesHeld(late, { mayBeLate: true }).words, /each on the screen once, some later than a second \(1 of 30 looks\)$/);
  const silent = withLines((second) => (second === 14 ? { page: null } : {}));
  assert.match(linesHeld(silent).words, /the page did not answer at once 1 of 30 times$/, "nobody saw anything wrong");
  assert.equal(linesHeld(silent).result, "passed");
  for (const [what, change] of [
    ["two of fifteen lines drawn", (_, count) => ({ page: drew(count, { lines: Math.min(2, count), missing: placesOf(count).slice(2).map(([start]) => start) }) })],
    ["one of fifteen", (_, count) => ({ page: drew(count, { lines: 1, missing: placesOf(count).slice(1).map(([start]) => start) }) })],
    ["each drawn three times", (_, count) => ({ page: drew(count, { lines: 3 * count, twice: 2 * count }) })],
    ["the page never heard of the last ones", (_, count) => ({ page: drew(Math.min(count, 9)) })],
    ["another page", (second) => (second > 20 ? { pages: 2 } : {})],
    ["the small bar", (second) => (second === 20 ? { shows: "bar" } : {})],
    ["the newest one never in sight", (second, count) => (second > 25 ? { page: drew(count, { newest: false }) } : {})]
  ]) for (const mayBeLate of [true, false]) assert.equal(linesHeld(withLines(change), { mayBeLate }).result, "FAILED", what);
  for (const [what, change] of [
    ["one answer in thirty", (second) => (second === 20 ? {} : { page: null })],
    ["no answer", () => ({ page: null })],
    ["no answer at the end", (second) => (second > 25 ? { page: null } : {})],
    ["two lines", () => ({ said: 2 })],
    ["a build that does not say which lines are drawn", (_, count) => ({ page: { lines: count, newest: true } })],
    ["a page whose lines nobody can tell apart", (_, count) => ({ page: drew(count, { missing: null }) })]
  ]) for (const mayBeLate of [true, false]) assert.equal(linesHeld(withLines(change), { mayBeLate }).result, "not measured", what);
  assert.equal(linesHeld(good).result, "not measured");
});

test("clock and busy: without lines in the window only the recording was measured, and that is no pass", () => {
  const slow = { code: 0, lines: [{ at: 1, text: "  every limit is 4 times as long: this computer is kept busy on purpose" }, ...lines] };
  const how = { workers: 8, slow: 4 };
  assert.equal(busy(good, how, withLines()).result, "not measured", "a build that does not know the longer limits");
  assert.match(busy(slow, how).words, /^only the window was .*no line stood in it$/);
  assert.equal(busy(slow, how).result, "not measured");
  assert.equal(busy(slow, how, withLines()).result, "passed");
  assert.equal(busy(slow, how, withLines((second) => (second > 20 ? { pages: 2 } : {}))).result, "FAILED");
  const jumps = Array.from({ length: 5 }, (_, i) => ({ at: 3_000 + i * 1_500, hours: 1 }));
  assert.equal(clock(good, jumps).result, "not measured");
  assert.match(clock(good, jumps).words, /no line stood in the window$/);
  assert.equal(clock(good, jumps, { run: withLines(), jumps }).result, "passed");
  assert.match(clock(good, jumps, { run: withLines(), jumps }).words, /all 15 came with the place they were given, and the call's age went on as before/);
  assert.equal(clock(good, jumps.slice(0, 1), { run: withLines(), jumps }).result, "not measured", "one look at it is no hour on");
  assert.equal(clock(good, jumps, { run: withLines(), jumps: jumps.slice(0, 1) }).result, "not measured");
  for (const [what, more] of [
    ["an hour on", (count) => ({ times: [...placesOf(count - 1), [3_600_000 + (count - 1) * 2_000, null]] })],
    ["a line left out", (count) => ({ times: placesOf(count + 1).toSpliced(1, 1) })],
    ["the call an hour older", () => ({ at: 3_609_300 })],
    ["the call without an age", () => ({ at: null })]
  ]) assert.equal(clock(good, jumps, { run: withLines((second, count) => (second === 9 ? { page: drew(count, more(count)) } : {})), jumps }).result, "FAILED", what);
  assert.equal(clock(good, jumps, { run: withLines(), jumps: [] }).result, "not measured");
  assert.equal(clock(good, jumps, { run: withLines((second) => (second === 9 ? { visible: false } : {})), jumps }).result, "FAILED");
});

test("the page keeps where each line stands, as it was told last, and passes every message on", () => {
  const hears = readFileSync(new URL("../../src-tauri/src/smoke/stands.rs", import.meta.url), "utf8").match(/const HEARS: &str = r#"(.*?)"#;/s)[1];
  const [callbacks, got] = [new Map(), []];
  const window = { __TAURI_INTERNALS__: { callbacks } };
  new Function("window", "console", "performance", hears)(window, { error() {} }, performance);
  callbacks.set(7, (data) => got.push(data));
  const say = (index, at_ms, line) => callbacks.get(7)({ index, message: { seq: index + 1, at_ms, data: line ? { line } : { state: "live" } } });
  say(0, 10, { id: "them-1", start_ms: 0 });
  say(1, 1_210, { id: "them-1", start_ms: 0, end_ms: 1_200 });
  say(2, 1_300);
  callbacks.get(7)({ event: "call:ask", payload: null });
  callbacks.get(7)({ index: 3, message: { seq: 4, at_ms: 5_000, data: { part: 1, lines: [{ id: "them-2", start_ms: 4_000 }, { id: "me-1", start_ms: 2_000, end_ms: 3_200 }] } } });
  assert.deepEqual(window.smokeHeard.times, { "them-1": [0, 1_200], "them-2": [4_000, null], "me-1": [2_000, 3_200] });
  assert.equal(window.smokeHeard.at, 5_000);
  assert.equal(got.length, 5);
  const says = (...drawn) => pageSays([{ box: [0, 0, 512, 310], lines: drawn.map(() => [10, 60, 170, 90]) }], window, drawn);
  assert.deepEqual(says("them-1", "me-1", "them-2"), { told: 3, missing: [], twice: 0, times: [[0, 1_200], [2_000, 3_200], [4_000, null]] });
  assert.deepEqual(says("them-1", "me-1").missing, [4_000]);
  assert.deepEqual(says("them-2", "them-2"), { told: 3, missing: [2_000], twice: 1, times: [[0, 1_200], [2_000, 3_200], [4_000, null]] }, "a list draws its newest lines, and the other one draws none");
  assert.equal(says(null, "me-1").missing, null);
  callbacks.get(7)({ index: 4, message: { seq: 5, at_ms: 6_000, data: { line_id: "me-1", reason: "echo" } } });
  assert.deepEqual(Object.keys(window.smokeHeard.times), ["them-1", "them-2"], "one that was taken back is not missed");
});

/** The page's own watch (LATE in smoke/freezes.rs), in this program: it has a clock and a timer too. */
test("the watch in the page sees every freeze over the limit, wherever it begins, and keeps what nobody read", async () => {
  const source = readFileSync(new URL("../../src-tauri/src/smoke/freezes.rs", import.meta.url), "utf8");
  const script = source.match(/const LATE: &str = r#"(.*?)"#;/s)[1].replace("PAGE_MS", source.match(/PAGE_MS: u64 = (\d+);/)[1]);
  const window = {};
  const asks = (seen) => JSON.parse(new Function("window", "performance", "setTimeout", `return ${script.replace("SEEN", seen)}`)(window, performance, (go, ms) => over || setTimeout(go, ms)));
  let over = false;
  assert.deepEqual(asks(0), [0, null], "from here on it is watched");
  const stand = (ms) => { for (const until = performance.now() + ms; performance.now() < until;); };
  for (let i = 0; i < 20; i++) {
    await new Promise((go) => setTimeout(go, 21 + i * 0.7));
    stand(55);
  }
  await new Promise((go) => setTimeout(go, 30));
  const [count, all] = asks(0);
  assert.ok(count >= 20, `${count} of 20 freezes of 55 ms`);
  assert.equal(all.length, count);
  assert.ok(all.every(([ago, ms]) => ms > 50 && ago >= ms), JSON.stringify(all));
  assert.equal(asks(0)[1].length, count, "asked again, it has them all");
  assert.deepEqual(asks(count), [count, []]);
  over = true;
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
  for (const run of [killed(good, 5_000), smaller(good, 5_000), narrow(good, {})]) assert.match(run.words, /does not keep its window open/);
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
  assert.deepEqual([...new Set(answers.map(([name]) => name))], ["List", "Resize", "ToCorner", "Keep", "Count"]);
  const csharp = {
    Join: (between, all) => all.join(between),
    Format: (_, form, ...values) => form.replaceAll(/\{\{|\}\}|\{(\d)[^}]*\}/g, (found, i) => (i === undefined ? found[0] : String(values[i])))
  };
  const read = ([, made]) => answer(new Function("string", "mode", "all", "there", "seen", "around", "CultureInfo", `return ${made}`)(csharp, { Width: 1024, Height: 768 }, ["[1024,768]", "[800,600]"], [0.5, 0.25], [1], [0.99], {}));
  assert.deepEqual(answers.map(read), [[[1024, 768], [800, 600]], [1024, 768], "ok", "ok", [{ way: "BitBlt", paper: 0.5, one: 0.25, control: 1, around: 0.99 }]]);
  // Its answer is made in PowerShell: "" is a quotation mark there.
  const ended = readFileSync(new URL("computer-windows.ps1", import.meta.url), "utf8").match(/^ {2}"(\{""ended.*\})"\s*$/m)[1];
  const says = (which) => answer(ended.replaceAll('""', '"').replace("$(@($pages | ForEach-Object { $_.ProcessId }) -join ',')", which).replace("$($family.Count)", "7").replace("$there", "true").replace("$at", "1766671200000"));
  assert.deepEqual(says("12,34"), { ended: [12, 34], family: 7, there: true, at: 1766671200000 });
  assert.deepEqual(says("").ended, [], "none was found");
  assert.throws(() => answer("ok"), /that is no answer: ok/);
  // Windows PowerShell takes the first two of "}}}" for a brace inside the number's format, and writes "F1}" and no number.
  const memory = readFileSync(new URL("computer-windows.ps1", import.meta.url), "utf8").match(/'(\{\{"app".*)', \$mb/)[1];
  const framework = (form, ...values) => form.replaceAll(/\{\{|\{(\d):((?:[^}]|\}\})*)\}|\}\}/g, (found, i, how) => (i === undefined ? found[0] : /^F\d$/.test(how) ? values[i].toFixed(how[1]) : how.replaceAll("}}", "}")));
  assert.deepEqual(answer(framework(memory, 68.72, 12.3)), { app: 68.7, page: 12.3 });
  assert.equal(framework('{{"app":{0:F1},"page":{1:F1}}}', 68.72, 12.3), '{"app":68.7,"page":F1}', "as it was measured on Windows 11");
});

test("a question of macOS: the app goes on, says what is, and records after the yes", () => {
  const words = "Nothing is recorded: this computer did not open its sound.";
  const other = { kind: "other", stands: 1, looks: 40, silent: 0, slowest: 900, told: [{ after: 10_400, words }, { after: 10_200, words }], began: null, yes: ["pressed yes", "pressed yes"], after: null, hears: true };
  const own = { ...other, kind: "own", told: [], after: 1_500, sound: 800, hears: null };
  assert.deepEqual([other, own].map((found) => question(found).result), ["passed", "passed"]);
  assert.match(question(other).words, /told after 10\.4 s and 10\.2 s: Nothing is recorded/);
  // Nothing was seen: no result.
  for (const found of [undefined, { ...other, stands: 0 }, { ...own, looks: 0 }, { ...own, yes: [] }, { ...own, yes: ["pressed yes", "no yes among: Deny"] }, { ...other, hears: false }, { ...other, hears: null }]) assert.equal(question(found).result, "not measured");
  // Whoever stands still, whichever question it is.
  for (const found of [other, own]) for (const still of [{ silent: 1 }, { slowest: 6_500 }]) assert.match(question({ ...found, ...still }).words, /^the app stood still behind the question/);
  // Another program's question: told each time, and in time. One that records its microphone meanwhile is right too.
  for (const told of [[], other.told.slice(1), [other.told[0], { after: 15_100, words }]]) assert.equal(question({ ...other, told }).result, "FAILED");
  assert.deepEqual([5_200, 15_100].map((began) => question({ ...other, told: [], began }).result), ["passed", "FAILED"]);
  // Its own question: never given up, and no second press.
  for (const wrong of [{ told: [{ words }] }, { after: null }, { after: 12_100 }, { sound: null }, { sound: 12_100 }]) assert.equal(question({ ...own, ...wrong }).result, "FAILED");
});

test("after which yes a recording began, by the times of 28 December 2026 on macOS 26", () => {
  const at = (time) => Date.parse(`2026-12-28T${time}Z`);
  const own = { kind: "own", stands: 1, looks: 61, silent: 0, slowest: 576, told: [], began: 28_133, yes: ["pressed yes", "pressed yes"], yesAt: [at("03:23:47.200"), at("03:24:12.900")], hears: null };
  const line = (time, words) => `${at(time)} ${time.slice(0, 8)} [echoledger] capture: ${words}`;
  const came = (time) => [line("03:23:49.000", "the other side isn't being recorded: this computer has not opened its sound yet; the microphone records on"), line(time, "the computer has opened its sound"), ""].join("\n");
  const judged = (began, sound) => question({ ...own, after: afterYes(at(began), own.yesAt), sound: soundAfter(sound, own.yesAt) });
  assert.match(judged("03:23:48.000", came("03:24:13.900")).words, /began by itself 0\.8 s after the yes for the microphone, and the computer's sound came 1\.0 s after its own$/);
  // An app that waits for both answers, as 2.3.1 does, loses all that is said in between: red, though it is quick after the second one.
  assert.match(judged("03:24:13.900", came("03:24:13.900")).words, /^the recording began only 26\.7 s after the yes for the microphone$/);
  assert.match(judged("03:24:05.000", came("03:24:13.900")).words, /^the recording began only 17\.8 s /);
  // One that began before anybody said yes did not begin because of it.
  assert.equal(judged("03:23:40.000", came("03:24:13.900")).result, "FAILED");
  // The computer's sound came late, or never.
  assert.match(judged("03:23:48.000", came("03:24:33.900")).words, /^the computer's sound came only 21\.0 s /);
  assert.match(judged("03:23:48.000", came("03:24:13.900").replace("has opened", "opens")).words, /^the computer's sound never came /);
  // Both looks of that run: 49 s of sound in 49 s. Ten seconds may be missing, not more, however far apart the looks are.
  assert.deepEqual([[49, 49.1], [154, 154.2], [50, 60], [49.9, 60], [60, 82], [39, 49.1], [0, 60]].map(([grew, between]) => tooLittle(grew, between)), [false, false, false, true, true, true, true]);
});

test("which tests a run makes: by hand, else as build.txt says, else the usual ones", here, () => {
  const folder = mkdtempSync(join(tmpdir(), "which-"));
  const file = join(folder, "build.txt");
  const which = (text, env = {}) => {
    writeFileSync(file, text);
    const ran = spawnSync("sh", [fileURLToPath(new URL("which.sh", import.meta.url)), file], { env: { PATH: process.env.PATH, ...env }, encoding: "utf8" });
    return ran.status === 0 ? ran.stdout.trim().split("\n") : ran.status;
  };
  const usual = ["only=plain,typing,clock,killed,changes,screen,narrow,busy,shared", "calls=headset,held,server", "minutes=180"];
  try {
    assert.deepEqual(which("ci/madad-desktop-9\n"), usual);
    assert.deepEqual(which("ci/madad-desktop-9\nonly: none\ncalls: fifty\n"), ["only=none", "calls=fifty", usual[2]]);
    assert.deepEqual(which("ci/madad-desktop-9\r\ncalls: fifty\r\n"), [usual[0], "calls=fifty", usual[2]]);
    assert.deepEqual(which("ci/madad-desktop-9\ncalls: fifty\n", { CALLS: "long", ONLY: "" }), [usual[0], "calls=long", usual[2]]);
    assert.deepEqual(which("ci/madad-39\nonly: none\ncalls: long\nminutes: 10\n"), ["only=none", "calls=long", "minutes=10"]);
    assert.deepEqual(which("ci/madad-39\ncalls: long\nminutes: 10\n", { MINUTES: "30" }), [usual[0], "calls=long", "minutes=30"]);
    assert.equal(which("ci/madad-39\nminutes: 10;id\n"), 1);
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
  const tools = [["screen-mac.swift", "CGMainDisplayID"], ["screen-windows.ps1", "Add-Type"], ["computer-windows.ps1", "Add-Type"], ["typist-windows.ps1", "Add-Type"], ["typist-mac.js", "Application("], ["say-yes-mac.js", "Application("], ["headset.swift", "switch "]];
  for (const [script, first] of tools) {
    const text = readFileSync(new URL(script, import.meta.url), "utf8");
    const asks = text.indexOf("github-hosted");
    assert.ok(asks > 0 && asks < text.indexOf(first), script);
    if (!script.startsWith("screen-")) continue;
    assert.match(text.replaceAll(/\r?\n(#|\/\/) /g, " "), /The (whole )?screen is counted in memory, never saved, never printed, and the test refuses to start outside GitHub \(the owner's screen is never read\)/);
  }
  // The one picture that is kept is of the place where the call window or its small bar stands, with the lines that the app made up
  // itself: a window of the app's own process that is on the screen and on top, and of no place that somebody names.
  const windows = readFileSync(new URL("screen-windows.ps1", import.meta.url), "utf8");
  const keep = windows.match(/public static string Keep\(.*?\n    \}/s)[0];
  assert.equal(windows.split(".Save(").length, 2, "one picture is saved");
  assert.ok(keep.includes("Keep(int pid, bool bar, string file)") && keep.includes("Own(pid, bar, out call);"));
  assert.match(windows, /if \(process != pid \|\| !IsWindowVisible\(window\) \|\| \(GetWindowLong\(window, -20\) & 8\) == 0 \|\| /);
  assert.ok(keep.includes("new Bitmap(call.Width, call.Height,") && keep.includes("Take(picture, call.Location);") && keep.includes(".Save("));
  // As much of the screen as the picture is large, from there on, and nothing else copies the screen.
  assert.ok(windows.includes("BitBlt(to, 0, 0, picture.Width, picture.Height, screen, from.X, from.Y,"));
  assert.equal(windows.split("BitBlt(to,").length, 2);
  assert.ok(!windows.includes(".CopyFromScreen("));
});

/** The recording's bar stands on top in both apps, whatever else does. */
const bar = { ...big, width: 420, height: 84 };
const captionsOfToday = { ...big, width: 460, height: 146 };
const showing = (...windows) => looks().map((one) => ({ ...one, windows: [{ ...big, onTop: false }, bar, ...windows] }));
/** One measured run: `took` is the app's own share and its page's, minute by minute; the first minute is the start. */
const measured = (app, took, more = {}) => ({
  app, summary: { failures: [] }, startedAt: 0, endedAt: 95_000, seen: showing(app === "today" ? captionsOfToday : big),
  minutes: [[90, 90], ...took].map(([own, page], i) => ({ minute: String(i + 1), phase: "recording", app_cpu_pct: String(own), webview_cpu_pct: String(page) })), ...more
});
const steady = (own, page) => Array.from({ length: 4 }, () => [own, page]);
const four = (today, now, last = now) => [measured("today", today), measured("new", now), measured("today", today), measured("new", last)];

test("processor: at most a tenth more than today's app, the app and its page together", () => {
  const same = processor(four(steady(12, 8), steady(13, 8.4)));
  assert.equal(same.result, "passed", same.words);
  assert.match(same.words, /today's app 20\.0 and 20\.0 %, the new one 21\.4 and 21\.4 % \(\+7 %/);
  assert.match(processor(four(steady(12, 8), steady(14, 9))).words, /\(\+15 %/);
  assert.equal(processor(four(steady(12, 8), steady(14, 9))).result, "FAILED");
  assert.equal(processor(four(steady(12, 8), steady(9, 8))).result, "passed", "less is good");
  assert.equal(processor(four(steady(2, 1), steady(2.5, 1.2))).result, "passed", "less than one point of a core");
  assert.equal(processor(four([[12, 8], [12, 8], [70, 60], [12, 8]], steady(12, 8))).result, "passed", "one wild minute decides nothing");
});

test("processor: what was not measured is not passed", () => {
  const good = steady(12, 8);
  assert.equal(processor(four(good, steady(13, 8), steady(20, 12))).result, "not measured", "the new app's two runs are too far apart");
  assert.equal(processor(four(good, good).slice(0, 3)).result, "not measured", "the new app ran once");
  assert.match(processor([measured("today", good, { seen: showing() }), ...four(good, good).slice(1)]).words, /^run 1 \(today app\): its captions window was not there 1\d of/, "only the bar");
  assert.equal(processor([measured("today", good), measured("new", steady(8, 6), { seen: showing() }), ...four(good, steady(8, 6)).slice(2)]).result, "not measured", "the new app shows only its bar, and takes less");
  assert.equal(processor([measured("today", good), measured("new", good, { seen: showing(captionsOfToday) }), ...four(good, good).slice(2)]).result, "not measured", "the new app shows the window of today");
  assert.equal(processor([measured("today", steady(12, 8)), measured("new", steady(20, 12)), measured("today", steady(25, 15)), measured("new", steady(20, 13))]).result, "not measured", "a restless machine does not pass either");
  assert.equal(processor([measured("today", good, { summary: null }), ...four(good, good).slice(1)]).result, "not measured");
  assert.equal(processor([measured("today", [[12, 8]]), ...four(good, good).slice(1)]).result, "not measured", "one minute only");
  assert.equal(processor([measured("today", steady(0, 0)), ...four(good, good).slice(1)]).result, "not measured", "nothing was read");
  const stopped = { summary: { failures: ["The app stopped."] } };
  assert.deepEqual(processor([measured("today", good, stopped), ...four(good, good).slice(1)]), { result: "not measured", words: "run 1 (today app): The app stopped." });
  assert.deepEqual(processor([measured("today", good), measured("new", good, stopped), ...four(good, good).slice(2)]), { result: "FAILED", words: "run 2 (new app): The app stopped." });
});

test("the rows of a measurement are read by their names, from both systems", () => {
  const row = { minute: "2", phase: "recording", app_cpu_pct: "12.5", webview_cpu_pct: "" };
  assert.deepEqual(minutes("minute,phase,app_cpu_pct,webview_cpu_pct\n2,recording,12.5,\n"), [row]);
  assert.deepEqual(minutes('"minute","phase","app_cpu_pct","webview_cpu_pct"\r\n"2","recording","12.5",""\r\n'), [row]);
});
