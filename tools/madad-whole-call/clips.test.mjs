import assert from 'node:assert/strict';
import test from 'node:test';

import { readCall } from './call.mjs';
import { priceOf, startsOf, withoutPieces } from './checks.mjs';
import { ALL_FAULTS, FAULTS } from './faults.mjs';

const [first, third, fifth] = [
  { n: 3, loudness: 3_000, start_ms: 9_200, end_ms: 11_700 },
  { n: 13, loudness: 3_000, start_ms: 40_500, end_ms: 43_000 },
  { n: 15, loudness: 5_000, start_ms: 48_100, end_ms: 49_900 },
];
const lines = [first, third, fifth];
const left = (clips, pieces) => withoutPieces(clips.map(([line, ms]) => ({ line, ms })), pieces, lines).map(({ ms }) => ms);

test('of a line that a break cut the piece and the rest are asked for', () => {
  assert.deepEqual(left([[third, 2_700], [third, 1_020]], [{ start_ms: 40_500, ms: 2_100 }]), []);
  assert.deepEqual(left([[fifth, 1_200]], [{ start_ms: 48_100, ms: 600 }]), []);
  assert.deepEqual(left([[first, 1_020]], [{ start_ms: 40_500, ms: 2_100 }]), [], 'the clip only knows how loud its line is');
});

test('each of the two once, with its own length and of its own line', () => {
  const piece = [{ start_ms: 40_500, ms: 2_100 }];
  assert.deepEqual(left([[third, 1_020], [third, 1_020]], piece), [1_020], 'a second time');
  assert.deepEqual(left([[third, 300], [third, 1_500]], piece), [300, 1_500], 'neither the piece nor the rest');
  assert.deepEqual(left([[fifth, 1_020], [undefined, 1_020]], piece), [1_020, 1_020], 'another line, and none at all');
  assert.deepEqual(left([[third, 1_020]], []), [1_020], 'nothing broke');
});

test('a line that was whole when it broke has no rest', () => {
  assert.deepEqual(left([[third, 400]], [{ start_ms: 40_500, ms: 2_500 }]), [400]);
});

test('three hours are played only by hand, and have a change of streams every quarter of an hour', () => {
  assert.ok(!ALL_FAULTS.includes('change-three-hours') && ALL_FAULTS.includes('change-usual') && ALL_FAULTS.length === Object.keys(FAULTS).length - 1);
  const { rounds, grant_s, starts } = FAULTS['change-three-hours'];
  const { duration_ms, lines } = readCall('changes', { rounds, grant_s });
  // The app asks for the next stream 880 s after one has opened (`stt/handover.rs`). Slower by 10 s at each change, there are as many.
  for (const every_s of [880, 890]) assert.equal(1 + Math.floor(duration_ms / 1000 / every_s), starts);
  assert.ok(duration_ms > 175 * 60_000 && duration_ms < 180 * 60_000, `${duration_ms / 60_000} minutes`);
  assert.equal(lines.at(-1).n, lines.length);
  assert.equal(startsOf(duration_ms), starts);
});

test('how often the live streams start does not hang on a moment', () => {
  // 40 s after a stream has opened the next one is asked for. When the last streams of these calls open, measured at GitHub and on a Mac.
  // After a loss that is at 62.8 s: in a call of 102.8 s the last question came 0.1 s before the end, or it did not come.
  const opens = { 'change-too-late': 62_800, 'change-refused': 62_800, 'change-late': 86_000, 'change-old-dies': 87_400, 'change-busy': 77_800 };
  for (const [name, opens_ms] of Object.entries(opens)) {
    const { duration_ms } = readCall('changes', FAULTS[name]);
    const from_the_end = Math.abs(duration_ms - (opens_ms + 40_000));
    assert.ok(from_the_end >= 4_000, `${name}: ${from_the_end} ms`);
  }
});

test('a call with the usual grants has a stream for every quarter of an hour, and no more', () => {
  assert.deepEqual([46_000, 870_000, 1_208_000, 4_190_000, 10_814_000].map(startsOf), [1, 1, 2, 5, 13]);
});

test('each company has its own price for a clip', () => {
  assert.equal(Math.round(priceOf({ engine: 'groq-whisper', ms: 3_000 })), 308, 'at least 10 s');
  assert.equal(Math.round(priceOf({ engine: 'gpt-transcribe', ms: 3_000 })), 225);
  assert.equal(Math.round(priceOf({ engine: 'assemblyai-sync', ms: 3_000 })), 250);
});
