import assert from "node:assert/strict";
import { test } from "node:test";
import { arrived, clock, FIRST, moments, typing } from "./verdict.mjs";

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
