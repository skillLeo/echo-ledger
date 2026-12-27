// Every way the lines of a real recording can be wrong turns its test red, and a good call passes. Run: node --test desktop/scripts/madad-window/
import assert from "node:assert/strict";
import { test } from "node:test";
import { counts, read, wrongIn } from "./lines.mjs";

const startedAt = 1_000_000;
const endedAt = startedAt + 300_000;
const call = { startedAt, endedAt };

/** A call of five minutes: a sentence every 8 s on each side, each in a line of its own. */
function good() {
  const said = [];
  for (let s = 8; s < 300; s += 8) for (const [side, first] of [["me", 10_001], ["them", 20_001]]) said.push({ at: startedAt + s * 1000, stream: side === "me" ? 1 : 2, side, said: first + s / 8 });
  const lines = said.map((one) => ({ side: one.side, from: one.at - startedAt - 5_000, to: one.at - startedAt, numbers: [one.said], translated: [one.said] }));
  return { said, lines };
}
const events = ({ said, lines }) => [{ at: startedAt, stream: 1, side: "me", opened: true, into: "ar" }, ...said, { at: endedAt + 9_000, lines }];
const without = (list, test) => list.filter((one) => !test(one));
const at = (s) => startedAt + s * 1000;

test("a call in which every sentence stands once is right", () => {
  assert.equal(wrongIn(events(good()), call), null);
  assert.deepEqual(counts(events(good())), { streams: 1, sentences: 74, lines: 74, translated: 74 });
});

test("a sentence that is lost, doubled, made up or on the wrong side is found", () => {
  const lost = good();
  lost.lines.splice(20, 1);
  // What is said in the last seconds may end after the call, so it is not asked for.
  assert.match(wrongIn(events(lost), call), /^1 of 72 sentences are in no line \(10012 at 88 s\)$/);
  const doubled = good();
  doubled.lines.push({ ...doubled.lines[20], from: 290_000, to: 291_000 });
  assert.match(wrongIn(events(doubled), call), /^1 sentences stand in the lines twice \(10012\)$/);
  // In one line, as when a new stream takes over and both have heard it.
  const together = good();
  together.lines[20].numbers.push(10_012);
  assert.match(wrongIn(events(together), call), /^1 sentences stand in the lines twice \(10012\)$/);
  const invented = good();
  invented.lines[20].numbers.push(10_900);
  assert.match(wrongIn(events(invented), call), /that nobody said \(10900\)/);
  const strayed = good();
  strayed.lines[20].side = "them";
  assert.match(wrongIn(events(strayed), call), /^1 sentences stand on the wrong side \(10012\)$/);
});

test("a translation that stands under another sentence is found, and one that is not there yet is none", () => {
  const other = good();
  other.lines[20].translated = [10_013];
  assert.match(wrongIn(events(other), call), /^1 translations stand under another sentence \(10013\)$/);
  const later = good();
  later.lines[20].translated = [];
  assert.equal(wrongIn(events(later), call), null);
});

test("the same sound in two lines is found, also when their sentences differ", () => {
  const twice = good();
  twice.lines[21].from = twice.lines[19].from + 500;
  assert.match(wrongIn(events(twice), call), /^two lines of them stand for the same 5 s of sound, 76 s after the start$/);
});

test("a call without captions, or with captions of one side only, is not right", () => {
  assert.match(wrongIn([], call), /^no captions/);
  const { said } = good();
  assert.match(wrongIn(said, call), /^the app never sent the lines of the call$/);
  const one = good();
  one.said = one.said.filter(({ side }) => side === "them");
  one.lines = one.lines.filter(({ side }) => side === "them");
  assert.match(wrongIn(events(one), call), /^no captions of me from 20 s to 295 s$/);
});

test("captions that stop in the middle are found", () => {
  const stopped = good();
  stopped.said = without(stopped.said, (one) => one.at > at(150));
  stopped.lines = without(stopped.lines, (one) => one.to > 150_000);
  assert.match(wrongIn(events(stopped), call), /^no captions of me from 144 s to 295 s$/);
});

test("while nobody answered, sentences may be missing; before it and 45 s after it not one", () => {
  const away = { from: at(70), to: at(190) };
  const gone = (from, to) => {
    const one = good();
    one.said = without(one.said, ({ at: when }) => when > at(70) && when < at(190));
    one.lines = without(one.lines, ({ to: end }) => end > from * 1000 && end < to * 1000);
    return one;
  };
  assert.equal(wrongIn(events(gone(62, 230)), { ...call, away }), null);
  assert.match(wrongIn(events(gone(50, 230)), { ...call, away }), /^2 of \d+ sentences are in no line \(10008 at 56 s, 20008 at 56 s\)$/);
  assert.match(wrongIn(events(gone(62, 250)), { ...call, away }), /sentences are in no line \(10031 at 240 s/);
  // They never came back.
  const never = gone(62, 400);
  never.said = without(never.said, ({ at: when }) => when > at(70));
  assert.match(wrongIn(events(never), { ...call, away }), /^no captions of me from 56 s to 295 s$/);
  // The time away excuses no sentence that stands there twice.
  const twice = gone(62, 230);
  twice.lines.push({ ...twice.lines[3], from: 200_000, to: 201_000 });
  assert.match(wrongIn(events(twice), { ...call, away }), /twice/);
});

test("a file that was cut off in the middle of a line is read up to there", () => {
  assert.deepEqual(read('{"at":1,"said":10001}\n\n{"at":2,"sa'), [{ at: 1, said: 10001 }]);
});
